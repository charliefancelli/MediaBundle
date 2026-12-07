<?php

namespace JoliCode\MediaBundle\Tests\Bridge\EasyAdmin\Controller;

use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use JoliCode\MediaBundle\Binary\Binary;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Asset\AssetRegistrar;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Config\Config;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Controller\MediaAdminController;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Paginator\MediaPaginator;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Router\MediaAdminRouter;
use JoliCode\MediaBundle\Conversion\Converter;
use JoliCode\MediaBundle\Library\LibraryContainer;
use JoliCode\MediaBundle\Metadata\MetadataManager;
use JoliCode\MediaBundle\Metadata\MetadataProvider;
use JoliCode\MediaBundle\Metadata\Model\MediaMetadata;
use JoliCode\MediaBundle\Metadata\Storage\MetadataStorageInterface;
use JoliCode\MediaBundle\Model\Media;
use JoliCode\MediaBundle\Resolver\Resolver;
use JoliCode\MediaBundle\Tests\Application\Doctrine\QueryCounterMiddleware;
use JoliCode\MediaBundle\Tests\Application\Entity\Page;
use JoliCode\MediaBundle\Tests\Application\Kernel;
use JoliCode\MediaBundle\Tests\Application\Security\TestMediaVoter;
use JoliCode\MediaBundle\Tests\Application\Usage\StaticMediaUsageProvider;
use JoliCode\MediaBundle\Tests\BaseTestCase;
use JoliCode\MediaBundle\Tests\Metadata\UnsavableMetadataStorage;
use JoliCode\MediaBundle\Usage\MediaUsage;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

class MediaAdminControllerTest extends WebTestCase
{
    private const METADATA_PATH = 'sub/folder/circle-pattern.png';

    private const OTHER_PATH = 'not_used/default.pdf';

    private const LONG_PATH = 'a-folder-with-a-very-long-name-level-1/a-folder-with-a-very-long-name-level-2/a-folder-with-a-very-long-name-level-3/a-folder-with-a-very-long-name-level-4/a-folder-with-a-very-long-name-level-5/a-folder-with-a-very-long-name-level-6/a-folder-with-a-very-long-name-level-7/a-folder-with-a-very-long-name-level-8/a-folder-with-a-very-long-name-level-9/a-folder-with-a-very-long-name-level-10/test.txt';

    private KernelBrowser $client;

    private EntityRepository $pageRepository;

    /**
     * @var list<string>
     */
    private array $uploadedPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $container = static::getContainer();

        /** @var EntityManagerInterface */
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->pageRepository = $entityManager->getRepository(Page::class);

        if (self::$kernel instanceof Kernel) {
            $application = new Application(self::$kernel);
            $application->setAutoExit(false);
            $application->run(new StringInput('doctrine:fixtures:load --purge-with-truncate --no-interaction --quiet'));
        }
    }

    protected function tearDown(): void
    {
        TestMediaVoter::$denyEditMetadata = false;

        $storage = static::getContainer()->get('test.joli_media.metadata.storage');
        \assert($storage instanceof MetadataStorageInterface);
        foreach ([self::METADATA_PATH, self::OTHER_PATH, self::LONG_PATH, ...$this->uploadedPaths] as $path) {
            $storage->delete('default', $path);
        }

        $originalStorage = $this->service('joli_media.library_container', LibraryContainer::class)->getDefault()->getOriginalStorage();
        foreach ($this->uploadedPaths as $path) {
            if ($originalStorage->has($path)) {
                $originalStorage->delete($path);
            }
        }

        StaticMediaUsageProvider::reset();

        parent::tearDown();
    }

    public function testMetadataTabIsDisplayed(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#tablist-tab-metadata');
        $this->assertSelectorExists('#tab-metadata');
        foreach (['alt', 'caption', 'copyright', 'tags'] as $field) {
            $this->assertCount(1, $crawler->filter(\sprintf('#tab-metadata [name="metadata[%s]"]', $field)), $field);
        }

        $this->assertSelectorExists('#tab-metadata input[name="metadata[tags]"][list="joli-media-tags"]');
        $this->assertSelectorExists('datalist#joli-media-tags');
    }

    public function testTheTagsDatalistSuggestsTheExistingTags(): void
    {
        $this->saveMetadata('Alt', 'Caption', 'Copyright', ['suggested-one', 'suggested-two']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);

        $options = $crawler->filter('datalist#joli-media-tags option')->each(static fn (Crawler $node): string => (string) $node->attr('value'));
        $this->assertContains('suggested-one', $options);
        $this->assertContains('suggested-two', $options);
    }

    public function testSavingMetadata(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form([
            'metadata[alt]' => 'A circle pattern',
            'metadata[caption]' => 'The caption',
            'metadata[copyright]' => 'Me',
            'metadata[tags]' => 'one, two ,One, three',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/media/show/' . self::METADATA_PATH . '?_tab=3');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-success', 'The metadata of the media "circle-pattern.png" were successfully saved');

        $metadata = $this->getMetadata();
        $this->assertSame('A circle pattern', $metadata?->getAlt());
        $this->assertSame('The caption', $metadata->getCaption());
        $this->assertSame('Me', $metadata->getCopyright());
        $this->assertSame(['one', 'two', 'three'], $metadata->getTags());
    }

    public function testSavingTheTitle(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $this->assertSame('metadata[title]', $crawler->filter('#tab-metadata form [name^="metadata["]')->first()->attr('name'));

        $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form([
            'metadata[title]' => 'Naïma Moutchou lors de sa visite au CHU de Guadeloupe',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/media/show/' . self::METADATA_PATH . '?_tab=3');
        $this->assertSame('Naïma Moutchou lors de sa visite au CHU de Guadeloupe', $this->getMetadata()?->getTitle());
    }

    public function testEmptyingTheEditorialFieldsKeepsTheUploadFacts(): void
    {
        $metadata = new MediaMetadata('default', self::METADATA_PATH);
        $metadata->recordUpload('IMG_4587.jpg', 'jane', new \DateTimeImmutable());
        $metadata->setTitle('A title');
        $storage = static::getContainer()->get('test.joli_media.metadata.storage');
        \assert($storage instanceof MetadataStorageInterface);
        $storage->save($metadata);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form([
            'metadata[title]' => '',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/media/show/' . self::METADATA_PATH . '?_tab=3');
        $metadata = $this->getMetadata();
        $this->assertNull($metadata?->getTitle());
        $this->assertSame('IMG_4587.jpg', $metadata?->getOriginalName());
    }

    public function testEmptyingEveryFieldDeletesTheMetadata(): void
    {
        $this->saveMetadata('Alt', 'Caption', 'Copyright', ['one']);
        $this->assertInstanceOf(MediaMetadata::class, $this->getMetadata());

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form([
            'metadata[alt]' => '',
            'metadata[caption]' => '',
            'metadata[copyright]' => '',
            'metadata[tags]' => '',
        ]);
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/media/show/' . self::METADATA_PATH . '?_tab=3');
        $this->assertNotInstanceOf(MediaMetadata::class, $this->getMetadata());
    }

    public function testInvalidMetadataIsRefused(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form([
            'metadata[alt]' => str_repeat('a', MediaMetadata::ALT_MAX_LENGTH + 1),
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-danger', 'Failed to save the metadata of the media "circle-pattern.png"');
        $this->assertSelectorTextContains('#tab-metadata #metadata_alt_error1', 'This value is too long');
        $this->assertNotInstanceOf(MediaMetadata::class, $this->getMetadata());
    }

    public function testEditingMetadataRequiresTheGrant(): void
    {
        TestMediaVoter::$denyEditMetadata = true;

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#tab-metadata');
        $this->assertSelectorNotExists('form[name="metadata"]');
        $this->assertCount(0, $crawler->filter('[name="metadata[alt]"]'));

        $this->client->request(Request::METHOD_POST, '/admin/media/show/' . self::METADATA_PATH, [
            'metadata' => ['alt' => 'Denied'],
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotInstanceOf(MediaMetadata::class, $this->getMetadata());
    }

    public function testAnInvalidSubmissionDoesNotTouchTheStoredMetadata(): void
    {
        $this->saveMetadata('Stored alt', 'Stored caption', 'Stored copyright', ['stored']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form([
            'metadata[alt]' => str_repeat('a', MediaMetadata::ALT_MAX_LENGTH + 1),
            'metadata[tags]' => 'changed, other',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-danger', 'Failed to save the metadata');
        $this->assertStoredMetadataIsUnchanged();
    }

    public function testADeniedSubmissionDoesNotTouchTheStoredMetadata(): void
    {
        $this->saveMetadata('Stored alt', 'Stored caption', 'Stored copyright', ['stored']);
        TestMediaVoter::$denyEditMetadata = true;

        $this->client->request(Request::METHOD_POST, '/admin/media/show/' . self::METADATA_PATH, [
            'metadata' => ['alt' => 'Denied', 'tags' => 'changed'],
        ]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertStoredMetadataIsUnchanged();
    }

    public function testAnUnavailableTabFallsBackToTheFirstOne(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH . '?_tab=9');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#tab-general.active');

        TestMediaVoter::$denyEditMetadata = true;
        $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH . '?_tab=3');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#tab-metadata');
    }

    public function testNothingMetadataRelatedIsDisplayedWhenTheMetadataAreDisabled(): void
    {
        $container = static::getContainer();
        // same wiring as the bridge, without the metadata services (what an application without metadata gets)
        $disabled = new MediaAdminController(
            $this->service('joli_media.library_container', LibraryContainer::class),
            $this->service('joli_media_easy_admin.config', Config::class),
            $this->service('joli_media.resolver', Resolver::class),
            $this->service('joli_media.converter', Converter::class),
            $this->service('translator', TranslatorInterface::class),
            $this->service('twig', Environment::class),
            $this->service('form.factory', FormFactoryInterface::class),
            $this->service('joli_media_easy_admin.router', MediaAdminRouter::class),
            $this->service('joli_media_easy_admin.paginator', MediaPaginator::class),
            $this->service('joli_media_easy_admin.asset.registrar', AssetRegistrar::class),
            $this->service('security.authorization_checker', AuthorizationCheckerInterface::class),
        );
        $disabled->setContainer($this->service('service_container', ContainerInterface::class));

        $container->set('joli_media_easy_admin.controller.admin', $disabled);

        $this->client->request(Request::METHOD_POST, '/admin/media/show/' . self::METADATA_PATH, [
            'metadata' => ['alt' => 'Ignored'],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#tablist-tab-metadata');
        $this->assertSelectorNotExists('#tab-metadata');
        $this->assertSelectorNotExists('datalist');
        $this->assertNotInstanceOf(MediaMetadata::class, $this->getMetadata());
    }

    public function testMetadataTabIsHiddenForTooLongPaths(): void
    {
        $this->assertGreaterThan(MediaMetadata::PATH_MAX_LENGTH, mb_strlen(self::LONG_PATH));

        $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::LONG_PATH);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#tablist-tab-metadata');
        $this->assertSelectorTextContains('#tab-metadata', 'The path of this media is too long');
        $this->assertSelectorNotExists('#tab-metadata form');
    }

    public function testImagesWithoutAltAreMarked(): void
    {
        $views = [
            'explore grid' => ['/admin/media/explore/sub/folder', null],
            'explore list' => ['/admin/media/explore/sub/folder', 'list'],
            'choose grid' => ['/admin/media/choose-file/sub/folder', 'grid'],
            'choose list' => ['/admin/media/choose-file/sub/folder', 'list'],
        ];

        foreach ($views as $label => [$url, $viewMode]) {
            $this->setViewMode($viewMode);
            $crawler = $this->client->request(Request::METHOD_GET, $url);
            $this->assertResponseIsSuccessful();
            $marker = $this->findMediaNode($crawler, 'circle-pattern.png')->filter('[data-joli-media-missing-alt]');
            $this->assertCount(1, $marker, $label);
            $this->assertNotSame('', (string) $marker->attr('title'), $label);
        }

        // a stored alt removes the marker
        $this->saveMetadata('A circle', '', '', []);
        foreach ($views as $label => [$url, $viewMode]) {
            $this->setViewMode($viewMode);
            $crawler = $this->client->request(Request::METHOD_GET, $url);
            $this->assertCount(1, $this->findMediaNode($crawler, 'circle-pattern.png'), $label);
            $this->assertCount(0, $this->findMediaNode($crawler, 'circle-pattern.png')->filter('[data-joli-media-missing-alt]'), $label);
        }

        // a document is never marked
        $this->setViewMode('grid');
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore');
        $pdf = $this->findInGalleryFromName($crawler, 'default.pdf');
        $this->assertCount(1, $pdf);
        $this->assertCount(0, $pdf->filter('[data-joli-media-missing-alt]'));
    }

    public function testTheMissingAltMarkerNeedsTheAltField(): void
    {
        // the kernel is rebooted between requests: the controller is swapped right before its only request
        $this->useController(['caption', 'copyright', 'tags']);
        $this->client->request(Request::METHOD_GET, '/admin/media/explore/sub/folder');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.gallery-grid-item__link');
        $this->assertSelectorNotExists('[data-joli-media-missing-alt]');
    }

    public function testTheListLoadsMetadataInOneQuery(): void
    {
        $this->saveMetadata('Alt', '', '', ['one']);

        QueryCounterMiddleware::reset();
        $this->client->request(Request::METHOD_GET, '/admin/media/explore/sub/folder');
        $this->assertResponseIsSuccessful();

        $queries = array_filter(
            QueryCounterMiddleware::getQueries(),
            static fn (string $sql): bool => str_contains($sql, 'joli_media_metadata') && str_starts_with(ltrim($sql), 'SELECT'),
        );
        $this->assertCount(1, $queries, implode("\n", $queries));
    }

    public function testFilterByTag(): void
    {
        $this->saveMetadata('Alt', '', '', ['sport']);
        $other = new MediaMetadata('default', self::OTHER_PATH);
        $other->setTags(['sport', 'other']);

        $storage = $this->service('test.joli_media.metadata.storage', MetadataStorageInterface::class);
        $storage->save($other);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore?tag=sport');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(2, 'ul.gallery-grid--files .gallery-grid-item');
        $this->assertSelectorCount(0, 'ul.gallery-grid--folders .gallery-grid-item');
        $hrefs = $crawler->filter('ul.gallery-grid--files .gallery-grid-item__link')->each(static fn (Crawler $node): string => (string) $node->attr('href'));
        $this->assertCount(2, array_filter($hrefs, static fn (string $href): bool => str_ends_with($href, self::METADATA_PATH) || str_ends_with($href, self::OTHER_PATH)));
        $this->assertSelectorTextContains('[data-joli-media-tag-filter]', 'Tag: sport');
        $this->assertStringEndsWith('/admin/media/explore', (string) $crawler->filter('[data-joli-media-tag-filter] a')->attr('href'));

        // the filter is recursive from the current folder
        $this->client->request(Request::METHOD_GET, '/admin/media/explore/sub?tag=sport');
        $this->assertSelectorCount(1, 'ul.gallery-grid--files .gallery-grid-item');

        // the media picker supports it too
        $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?tag=sport');
        $this->assertSelectorCount(2, 'ul.gallery-grid--files .gallery-grid-item');

        $this->client->request(Request::METHOD_GET, '/admin/media/explore?tag=unknown');
        $this->assertSelectorCount(0, 'ul.gallery-grid--files .gallery-grid-item');
    }

    public function testThePaginationKeepsTheTag(): void
    {
        $paginator = $this->service('joli_media_easy_admin.paginator', MediaPaginator::class);
        $paginator->paginateMedias(['items' => [], 'total' => 100, 'page' => 1, 'perPage' => 20], 'explore', 'sub', '', 'sport');

        $this->assertStringContainsString('tag=sport', $paginator->generateUrlForPage(2));
        $this->assertStringContainsString('page=2', $paginator->generateUrlForPage(2));
    }

    public function testTagsLinkToTheFilteredList(): void
    {
        $this->saveMetadata('Alt', '', '', ['sport', 'to see']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);

        $links = $crawler->filter('#tab-general a[data-joli-media-tag]');
        $this->assertCount(2, $links);
        $this->assertSame('sport', trim($links->eq(0)->text()));
        $this->assertStringEndsWith('/admin/media/explore?tag=sport', (string) $links->eq(0)->attr('href'));
        $this->assertStringEndsWith('/admin/media/explore?tag=to%20see', (string) $links->eq(1)->attr('href'));
    }

    public function testAStaleTaggedRowIsSkipped(): void
    {
        $this->saveMetadata('Alt', '', '', ['stale-test']);
        $gone = new MediaMetadata('default', 'sub/folder/gone.png');
        $gone->setTags(['stale-test']);

        $storage = $this->service('test.joli_media.metadata.storage', MetadataStorageInterface::class);
        $storage->save($gone);

        try {
            $this->client->request(Request::METHOD_GET, '/admin/media/explore?tag=stale-test');
            $this->assertResponseIsSuccessful();
            $this->assertSelectorCount(1, 'ul.gallery-grid--files .gallery-grid-item');
            $this->assertSelectorTextContains('ul.gallery-grid--files', 'circle-pattern.png');
        } finally {
            $storage->delete('default', 'sub/folder/gone.png');
        }
    }

    public function testTheTagFilterIsIgnoredWithoutTheTagsField(): void
    {
        $this->saveMetadata('Alt', '', '', ['sport']);
        $this->useController(['alt', 'caption', 'copyright']);

        $this->client->request(Request::METHOD_GET, '/admin/media/explore?tag=sport');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-joli-media-tag-filter]');
        // not filtered: the directories are listed
        $this->assertSelectorExists('ul.gallery-grid--folders .gallery-grid-item');
    }

    public function testTagsAreNotLinkedWithoutTheTagsField(): void
    {
        $this->saveMetadata('Alt', '', '', ['sport']);
        $this->useController(['alt', 'caption', 'copyright']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('a[data-joli-media-tag]'));
    }

    public function testTheSearchFormsKeepTheTag(): void
    {
        $this->saveMetadata('Alt', '', '', ['sport']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore?tag=sport');
        $this->assertSame('sport', $crawler->filter('form[data-component="media-search"] input[name="tag"]')->attr('value'));

        // submitting the explore form searches inside the tagged medias
        $this->client->submit($crawler->filter('form[data-component="media-search"]')->form(['query' => 'circle']));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('tag=sport', $this->client->getRequest()->getUri());
        $this->assertSelectorCount(1, 'ul.gallery-grid--files .gallery-grid-item');
        $this->assertSelectorExists('[data-joli-media-tag-filter]');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?tag=sport');
        $this->assertSame('sport', $crawler->filter('form[data-component="media-search"] input[name="tag"]')->attr('value'));

        // submitting the form searches inside the tagged medias
        $form = $crawler->filter('form[data-component="media-search"]')->form(['query' => 'circle']);
        $this->client->submit($form);
        $this->assertSelectorCount(1, 'ul.gallery-grid--files .gallery-grid-item');
        $this->assertStringContainsString('tag=sport', $this->client->getRequest()->getUri());

        $form = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?tag=sport')->filter('form[data-component="media-search"]')->form(['query' => 'nothing-like-this']);
        $this->client->submit($form);
        $this->assertSelectorCount(0, 'ul.gallery-grid--files .gallery-grid-item');

        $this->assertSelectorExists('[data-joli-media-tag-filter]');
    }

    public function testTheViewModeLinksKeepTheSearchAndTheTag(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?tag=sport&query=circle');
        $href = (string) $crawler->filter('.joli-media-view-switch a')->first()->attr('href');
        $this->assertStringContainsString('view_mode=list', $href);
        $this->assertStringContainsString('tag=sport', $href);
        $this->assertStringContainsString('query=circle', $href);

        $this->client->request(Request::METHOD_GET, $href);
        $this->assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        $this->assertStringContainsString('tag=sport', $location);
        $this->assertStringContainsString('query=circle', $location);
        $this->assertStringNotContainsString('view_mode', $location);
    }

    public function testTheSearchResetLinkKeepsTheTag(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore?tag=sport&query=circle');

        $href = (string) $crawler->filter('.content-search-reset')->attr('href');
        $this->assertStringContainsString('tag=sport', $href);
        $this->assertStringNotContainsString('query=', $href);
    }

    public function testTheViewModeRedirectDropsAnIgnoredTag(): void
    {
        $this->useController(['alt', 'caption', 'copyright']);

        $this->client->request(Request::METHOD_GET, '/admin/media/explore?view_mode=list&tag=sport&query=circle');

        $this->assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        $this->assertStringContainsString('query=circle', $location);
        $this->assertStringNotContainsString('tag=', $location);
    }

    public function testAMetadataSubmissionWithoutAValidCsrfTokenIsRefused(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form([
            'metadata[alt]' => 'Forged',
            'metadata[_token]' => 'not-the-token',
        ]);
        $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-danger', 'Failed to save the metadata');
        $this->assertNotInstanceOf(MediaMetadata::class, $this->getMetadata());
    }

    public function testAFailedSaveShowsTheStoredMetadata(): void
    {
        $this->saveMetadata('Stored alt', 'Stored caption', 'Stored copyright', ['stored']);

        // a manager whose storage cannot save, kept for both requests
        $this->client->disableReboot();
        $provider = $this->service('joli_media.metadata.provider', MetadataProvider::class);
        $this->useController(['alt', 'caption', 'copyright', 'tags'], null, new MetadataManager(new UnsavableMetadataStorage($this->service('doctrine', Registry::class)), $provider, new EventDispatcher()));

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form([
            'metadata[alt]' => 'Not saved',
            'metadata[tags]' => 'changed, other',
        ]);
        $crawler = $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.alert-danger', 'Failed to save the metadata');
        // the tags of the media page are the stored ones, not the submitted ones
        $this->assertSame(['stored'], $crawler->filter('#tab-general a[data-joli-media-tag]')->each(static fn (Crawler $node): string => trim($node->text())));
        // the submitted values stay in the form, to be fixed and submitted again
        $this->assertSame('Not saved', $crawler->filter('#tab-metadata [name="metadata[alt]"]')->attr('value'));
        $this->assertStoredMetadataIsUnchanged();
    }

    public function testTheMetadataFlashesEscapeTheMediaName(): void
    {
        $path = 'sub/x<i>y.png';
        $originalStorage = $this->service('joli_media.library_container', LibraryContainer::class)->getDefault()->getOriginalStorage();
        $binary = new Binary('image/png', 'png', BaseTestCase::getFixtureBinaryContent(BaseTestCase::PNG_FIXTURE_PATH));
        (new Media($path, $originalStorage, $binary))->store();

        try {
            $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . rawurlencode('sub') . '/' . rawurlencode('x<i>y.png'));
            $this->assertResponseIsSuccessful();
            $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form(['metadata[alt]' => 'An alt']);
            $this->client->submit($form);
            $crawler = $this->client->followRedirect();

            $this->assertSelectorTextContains('.alert-success', 'x<i>y.png');
            $this->assertCount(0, $crawler->filter('.alert-success i'));

            $form = $crawler->filter('#tab-metadata form')->selectButton('Save the metadata')->form(['metadata[alt]' => str_repeat('a', MediaMetadata::ALT_MAX_LENGTH + 1)]);
            $crawler = $this->client->submit($form);

            $this->assertSelectorTextContains('.alert-danger', 'x<i>y.png');
            $this->assertCount(0, $crawler->filter('.alert-danger i'));
        } finally {
            $this->service('test.joli_media.metadata.storage', MetadataStorageInterface::class)->delete('default', $path);
            $originalStorage->delete($path);
        }
    }

    public function testTheRenderedPaginationKeepsTheTag(): void
    {
        $this->saveMetadata('Alt', '', '', ['sport']);
        $other = new MediaMetadata('default', self::OTHER_PATH);
        $other->setTags(['sport']);
        $this->service('test.joli_media.metadata.storage', MetadataStorageInterface::class)->save($other);

        $this->useController(['alt', 'caption', 'copyright', 'tags'], 1);
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore?tag=sport');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(1, 'ul.gallery-grid--files .gallery-grid-item');

        $links = $crawler->filter('.pagination a')->each(static fn (Crawler $node): string => (string) $node->attr('href'));
        $pageLinks = array_filter($links, static fn (string $href): bool => str_contains($href, 'page=2'));
        $this->assertNotEmpty($pageLinks);
        foreach ($pageLinks as $href) {
            $this->assertStringContainsString('tag=sport', $href);
        }
    }

    public function testDeleteBlockedByAProviderUsageWithoutField(): void
    {
        StaticMediaUsageProvider::setUsages('default', 'not_used/default.pdf', [
            new MediaUsage('Footer block', blocksDeletion: true),
        ]);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/not_used/default.pdf');
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="delete"]')->form());
        $this->assertResponseRedirects('/admin/media/show/not_used/default.pdf?_tab=4');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'The media "not_used/default.pdf" is used in one place: Footer block. It cannot be deleted.');
    }

    public function testUsagesTabListsTheUsages(): void
    {
        StaticMediaUsageProvider::setUsages('default', 'restrict.pdf', [
            new MediaUsage('Footer <b>block</b>', field: 'content', editUrl: '/blocks/12/edit?a=1&b=2', blocksDeletion: true),
        ]);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/restrict.pdf?_tab=4');
        $this->assertResponseIsSuccessful();

        $this->assertSelectorExists('#tablist-tab-usages.active');
        $this->assertSelectorExists('#tab-usages.active');

        $rows = $crawler->filter('#tab-usages tr.usage');
        // two Page entities (Doctrine) + the provider one
        $this->assertCount(3, $rows);

        $pageRows = $rows->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Page'));
        $this->assertGreaterThanOrEqual(2, \count($pageRows));
        $editLink = $pageRows->first()->filter('a.usage-edit-link');
        $this->assertCount(1, $editLink);
        $this->assertMatchesRegularExpression('#/admin/.*(page|Page).*edit#i', (string) $editLink->attr('href'));

        $providerRow = $rows->last();
        $this->assertStringContainsString('Footer <b>block</b>', $providerRow->filter('td')->first()->text());
        $this->assertCount(1, $providerRow->filter('.badge-danger'));
        $this->assertSame('content', $providerRow->filter('code')->text());
        $this->assertSame('/blocks/12/edit?a=1&b=2', $providerRow->filter('a.usage-edit-link')->attr('href'));
        $this->assertStringNotContainsString('<b>block</b>', (string) $this->client->getResponse()->getContent());
    }

    public function testTheUsagesTabSaysWhenTheListIsTruncated(): void
    {
        StaticMediaUsageProvider::setUsages('default', 'not_used/default.pdf', array_map(
            static fn (int $number): MediaUsage => new MediaUsage('Block ' . $number, blocksDeletion: true),
            range(1, 51),
        ));

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/not_used/default.pdf?_tab=4');

        $this->assertCount(50, $crawler->filter('#tab-usages tr.usage'));
        $this->assertStringContainsString('(50+)', $crawler->filter('#tablist-tab-usages')->text());
        $this->assertSelectorTextContains('#tab-usages .usages-truncated', 'More usages are not shown');
        $this->assertStringNotContainsString('Block 51', (string) $this->client->getResponse()->getContent());

        $this->client->submit($this->client->getCrawler()->filter('form[name="delete"]')->form());
        $this->assertResponseRedirects('/admin/media/show/not_used/default.pdf?_tab=4');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'The media "not_used/default.pdf" is used in more than 50 places, among which: Block 1, Block 2');
        $this->assertStringNotContainsString('Block 51', $this->client->getCrawler()->filter('.alert-danger')->text());
    }

    public function testUsagesAtTheLimitAreNotReportedAsTruncated(): void
    {
        StaticMediaUsageProvider::setUsages('default', 'not_used/default.pdf', array_map(
            static fn (int $number): MediaUsage => new MediaUsage('Block ' . $number),
            range(1, 50),
        ));

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/not_used/default.pdf?_tab=4');

        $this->assertCount(50, $crawler->filter('#tab-usages tr.usage'));
        $this->assertStringContainsString('(50)', $crawler->filter('#tablist-tab-usages')->text());
        $this->assertSelectorNotExists('#tab-usages .usages-truncated');
    }

    public function testUnusedMediaShowsNoUsage(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/media/show/not_used/default.pdf?_tab=4');
        $this->assertResponseIsSuccessful();

        $this->assertSelectorExists('#tablist-tab-usages');
        $this->assertSelectorTextContains('#tab-usages', 'This media is not used anywhere.');
        $this->assertSelectorNotExists('#tab-usages tr.usage');
    }

    public function testRefusedDeletionListsTheUsages(): void
    {
        StaticMediaUsageProvider::setUsages('default', 'restrict.pdf', [
            new MediaUsage('Footer <b>block</b>', blocksDeletion: true),
        ]);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/restrict.pdf');
        $this->client->submit($crawler->filter('form[name="delete"]')->form());

        $this->assertResponseRedirects('/admin/media/show/restrict.pdf?_tab=4');
        $this->client->followRedirect();
        $this->assertSelectorExists('#tab-usages.active');
        $flash = $this->client->getCrawler()->filter('.alert-danger')->text();
        $this->assertStringContainsString('The media "restrict.pdf" is used in 3 places: ', $flash);
        $this->assertStringContainsString('Footer <b>block</b>', $flash, 'The label is displayed as text, not interpreted as HTML.');
        $this->assertSelectorNotExists('.alert-danger b');
    }

    public function testUnavailableTabsFallBackToTheGeneralTab(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/media/show/restrict.pdf?_tab=9');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#tablist-tab-general.active');
        $this->assertSelectorNotExists('#tablist-tab-usages.active');

        // not processable: no variations tab
        $this->client->request(Request::METHOD_GET, '/admin/media/show/restrict.pdf?_tab=2');
        $this->assertSelectorExists('#tab-general.active');
    }

    public function testWithoutUsageFinderTheDeletionMessageIsEscapedAndTheTabIsNotRequested(): void
    {
        StaticMediaUsageProvider::setUsages('default', 'not_used/default.pdf', [
            new MediaUsage('Footer <b>block</b>', blocksDeletion: true),
        ]);
        $this->client->disableReboot();

        $container = static::getContainer();
        /** @var LibraryContainer $libraries */
        $libraries = $container->get('joli_media.library_container');
        /** @var Config $config */
        $config = $container->get('joli_media_easy_admin.config');
        /** @var Resolver $resolver */
        $resolver = $container->get('joli_media.resolver');
        /** @var Converter $converter */
        $converter = $container->get('joli_media.converter');
        /** @var TranslatorInterface $translator */
        $translator = $container->get('translator');
        /** @var Environment $twig */
        $twig = $container->get('twig');
        /** @var FormFactoryInterface $formFactory */
        $formFactory = $container->get('form.factory');
        /** @var MediaAdminRouter $router */
        $router = $container->get('joli_media_easy_admin.router');
        /** @var MediaPaginator $paginator */
        $paginator = $container->get('joli_media_easy_admin.paginator');
        /** @var AssetRegistrar $assetRegistrar */
        $assetRegistrar = $container->get('joli_media_easy_admin.asset.registrar');
        /** @var AuthorizationCheckerInterface $authorizationChecker */
        $authorizationChecker = $container->get('security.authorization_checker');
        $controller = new MediaAdminController($libraries, $config, $resolver, $converter, $translator, $twig, $formFactory, $router, $paginator, $assetRegistrar, $authorizationChecker);
        $container->set('joli_media_easy_admin.controller.admin', $controller);
        $controller->setContainer($container);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/not_used/default.pdf');
        $this->assertSelectorNotExists('#tablist-tab-usages');

        // without the finder the usages tab does not exist, whatever the requested tab
        $this->client->request(Request::METHOD_GET, '/admin/media/show/sub/folder/circle-pattern.png?_tab=4');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#tablist-tab-general.active');
        $this->assertSelectorNotExists('#tablist-tab-usages');
        $this->assertSelectorNotExists('#tab-usages');
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/not_used/default.pdf');
        $this->client->submit($crawler->filter('form[name="delete"]')->form());

        $this->assertResponseRedirects('/admin/media/show/not_used/default.pdf');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'The media "not_used/default.pdf" is used by "Footer <b>block</b>". It cannot be deleted.');
        $this->assertSelectorNotExists('.alert-danger b');
    }

    public function testRefusedFolderDeletionListsTheUsages(): void
    {
        StaticMediaUsageProvider::setUsages('default', 'sub/folder/circle-pattern.png', [
            new MediaUsage('Footer block', blocksDeletion: true),
        ]);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore/sub/folder');
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="delete_directory"]')->form());
        // the folder delete form lives on the explorer
        $this->assertResponseRedirects('/admin/media/explore/sub/folder');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'The media "sub/folder/circle-pattern.png" is used in 5 places: ');
        $this->assertSelectorTextContains('.alert-danger', 'Footer block');
    }

    public function testDelete(): void
    {
        // MediaDeleteBehavior::RESTRICT
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore');
        $media = $this->findInGalleryFromName($crawler, 'restrict.pdf');
        $crawler = $this->client->click($media->link());
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="delete"]')->form());
        $this->assertResponseRedirects('/admin/media/show/restrict.pdf?_tab=4');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'The media "restrict.pdf" is used in 2 places: ');

        // MediaDeleteBehavior::SET_NULL
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore');
        $media = $this->findInGalleryFromName($crawler, 'set_null.pdf');
        $crawler = $this->client->click($media->link());
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="delete"]')->form());
        $this->assertResponseRedirects('/admin/media/explore');
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-success', 'Media "set_null.pdf" deleted successfully');

        $this->client->request(Request::METHOD_GET, '/admin/media/show/set_null.pdf');
        $this->assertResponseStatusCodeSame(404);

        /** @var Page $page */
        $page = $this->pageRepository->findOneBy(['title' => 'Page 1']);
        $this->assertNull($page->getMediaSetNull());

        // no MediaDeleteBahavior defined
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore');
        $media = $this->findInGalleryFromName($crawler, 'default.pdf');
        $crawler = $this->client->click($media->link());
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form[name="delete"]')->form());
        $this->assertResponseRedirects('/admin/media/explore');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-success', 'Media "default.pdf" deleted successfully');

        $this->client->request(Request::METHOD_GET, '/admin/media/show/default.pdf');
        $this->assertResponseStatusCodeSame(404);

        /** @var Page $page */
        $page = $this->pageRepository->findOneBy(['title' => 'Page 1']);
        $this->assertSame('default.pdf', $page->getMediaDefault()->getPath());
    }

    public function testUploadRecordsTheOriginalNameAndTheUploader(): void
    {
        $response = $this->uploadFile('sub/folder', 'WhatsApp Image 2026-12-02 at 10.32.14.png');

        $path = 'sub/folder/WhatsApp Image 2026-12-02 at 10.32.14.png';
        $this->uploadedPaths[] = $path;
        $this->assertSame($path, $response['mediaUrl']);

        $provider = static::getContainer()->get('joli_media.metadata.provider');
        \assert($provider instanceof MetadataProvider);
        $provider->reset();
        $metadata = $provider->get($path, 'default');

        $this->assertSame('WhatsApp Image 2026-12-02 at 10.32.14.png', $metadata?->getOriginalName());
        $this->assertInstanceOf(\DateTimeImmutable::class, $metadata->getUploadedAt());
        $this->assertNull($metadata->getTitle());
    }

    public function testTheUploaderPreviewCarriesTheTitleField(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/media/explore');

        $this->assertSelectorExists('[data-component="uploader-preview-template"] [data-upload-title][hidden] input[data-upload-title-input][maxlength="255"]');
    }

    public function testUploadOffersTheTitleOnlyWithTheGrant(): void
    {
        $response = $this->uploadFile('sub/folder', 'title-offered.png');
        $this->uploadedPaths[] = 'sub/folder/title-offered.png';
        $this->assertStringEndsWith('/admin/media/metadata-title', $response['titleUrl']);
        $this->assertNotEmpty($response['titleToken']);

        TestMediaVoter::$denyEditMetadata = true;
        $response = $this->uploadFile('sub/folder', 'title-refused.png');
        $this->uploadedPaths[] = 'sub/folder/title-refused.png';
        $this->assertArrayNotHasKey('titleUrl', $response);
        $this->assertArrayNotHasKey('titleToken', $response);
    }

    public function testTheTitleIsSavedFromTheUploader(): void
    {
        $response = $this->uploadFile('sub/folder', 'to-be-titled.png');
        $path = 'sub/folder/to-be-titled.png';
        $this->uploadedPaths[] = $path;

        $this->client->request(Request::METHOD_POST, $response['titleUrl'], ['metadata_title' => [
            'key' => $path,
            'title' => '  Naïma Moutchou lors de sa visite au CHU  ',
            '_token' => $response['titleToken'],
        ]]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(['title' => 'Naïma Moutchou lors de sa visite au CHU'], json_decode((string) $this->client->getResponse()->getContent(), true));

        $provider = static::getContainer()->get('joli_media.metadata.provider');
        \assert($provider instanceof MetadataProvider);
        $provider->reset();
        $metadata = $provider->get($path, 'default');
        $this->assertSame('Naïma Moutchou lors de sa visite au CHU', $metadata?->getTitle());
        $this->assertSame('to-be-titled.png', $metadata->getOriginalName());
    }

    public function testTheTitleRouteRefusesAnInvalidToken(): void
    {
        $response = $this->uploadFile('sub/folder', 'bad-token.png');
        $path = 'sub/folder/bad-token.png';
        $this->uploadedPaths[] = $path;

        $this->client->request(Request::METHOD_POST, $response['titleUrl'], ['metadata_title' => [
            'key' => $path,
            'title' => 'A title',
            '_token' => 'invalid',
        ]]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertNull($this->getMetadataOf($path)?->getTitle());

        $this->client->request(Request::METHOD_POST, $response['titleUrl'], ['metadata_title' => [
            'key' => $path,
            'title' => str_repeat('a', MediaMetadata::TITLE_MAX_LENGTH + 1),
            '_token' => $response['titleToken'],
        ]]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertNull($this->getMetadataOf($path)?->getTitle());

        // a malformed key, or one which leaves its folder, is refused without being resolved
        foreach ([['x'], 'sub/folder/../folder/bad-token.png', '../bad-token.png'] as $key) {
            $this->client->request(Request::METHOD_POST, $response['titleUrl'], ['metadata_title' => [
                'key' => $key,
                'title' => 'A title',
                '_token' => $response['titleToken'],
            ]]);
            $this->assertResponseStatusCodeSame(400, var_export($key, true));
        }
        $this->assertNull($this->getMetadataOf($path)?->getTitle());

        $this->client->request(Request::METHOD_POST, $response['titleUrl'], ['metadata_title' => [
            'key' => 'sub/folder/missing.png',
            'title' => 'A title',
            '_token' => $response['titleToken'],
        ]]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testTheTitleRouteRequiresTheGrant(): void
    {
        $response = $this->uploadFile('sub/folder', 'no-grant.png');
        $path = 'sub/folder/no-grant.png';
        $this->uploadedPaths[] = $path;

        TestMediaVoter::$denyEditMetadata = true;
        $this->client->request(Request::METHOD_POST, $response['titleUrl'], ['metadata_title' => [
            'key' => $path,
            'title' => 'A title',
            '_token' => $response['titleToken'],
        ]]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNull($this->getMetadataOf($path)?->getTitle());
    }

    public function testANewUploadDoesNotInheritTheMetadataOfAFileDeletedOutsideOfTheLibrary(): void
    {
        $path = 'sub/folder/reused-name.png';
        $stale = new MediaMetadata('default', $path);
        $stale->setTitle('An old title');
        $stale->setAlt('An old alt');
        $storage = static::getContainer()->get('test.joli_media.metadata.storage');
        \assert($storage instanceof MetadataStorageInterface);
        $storage->save($stale);

        $this->uploadFile('sub/folder', 'reused-name.png');
        $this->uploadedPaths[] = $path;

        $metadata = $this->getMetadataOf($path);
        $this->assertSame('reused-name.png', $metadata?->getOriginalName());
        $this->assertNull($metadata->getTitle());
        $this->assertNull($metadata->getAlt());
    }

    public function testATooLongPathIsOfferedNoTitle(): void
    {
        $directory = str_repeat('d', 120) . '/' . str_repeat('e', 120);
        $name = str_repeat('f', 30) . '.png';
        $path = $directory . '/' . $name;
        $originalStorage = $this->service('joli_media.library_container', LibraryContainer::class)->getDefault()->getOriginalStorage();
        $originalStorage->createDirectory($directory);

        try {
            $response = $this->uploadFile($directory, $name);

            $this->assertSame($path, $response['mediaUrl']);
            $this->assertArrayNotHasKey('titleUrl', $response);
            $this->assertNotInstanceOf(MediaMetadata::class, $this->getMetadataOf($path));
        } finally {
            // the deletion listeners refuse such a path: the files are removed from the disk
            $projectDir = static::getContainer()->getParameter('kernel.project_dir');
            \assert(\is_string($projectDir));
            (new Filesystem())->remove($projectDir . '/public/media/original/' . str_repeat('d', 120));
        }

        $offer = $this->uploadFile('sub/folder', 'long-path-offer.png');
        $this->uploadedPaths[] = 'sub/folder/long-path-offer.png';
        $this->client->request(Request::METHOD_POST, $offer['titleUrl'], ['metadata_title' => [
            'key' => $path,
            'title' => 'A title',
            '_token' => $offer['titleToken'],
        ]]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAPunctuationOnlyQueryIsNoSearch(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore?query=' . rawurlencode(" ' - "));

        $this->assertResponseIsSuccessful();
        $this->assertSame('false', $crawler->filter('[data-search-active]')->attr('data-search-active'));
    }

    public function testUploadAtRoot(): void
    {
        // test upload at the root of the media library
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form[name="upload"]');
        $form = $crawler->filter('form[name="upload"]')->form();

        $tmpFile = tempnam(sys_get_temp_dir(), 'upload-test');
        copy(__DIR__ . '/../../../../fixtures/circle-pattern.png', $tmpFile);

        $phpValues = $form->getPhpValues();
        unset($phpValues['upload']['path']);

        $this->client->request($form->getMethod(), $form->getUri(), $phpValues, [
            'upload' => [
                'file' => new UploadedFile(
                    $tmpFile,
                    'circle-pattern.png',
                    'image/png',
                    null,
                    true,
                ),
            ],
        ]);

        $this->assertResponseFormatSame('json');
        $this->assertResponseIsSuccessful();
        $responseContent = $this->client->getResponse()->getContent();
        $this->assertIsString($responseContent);

        $response = json_decode($responseContent, true);
        $this->assertArrayHasKey('files', $response);
        $this->assertCount(1, $response['files']);

        $this->assertArrayHasKey('name', $response['files'][0]);
        $this->assertArrayHasKey('url', $response['files'][0]);
        $this->assertArrayHasKey('size', $response['files'][0]);
        $this->assertArrayHasKey('type', $response['files'][0]);
        $this->assertArrayHasKey('thumbnailUrl', $response['files'][0]);
        $this->assertArrayHasKey('link', $response['files'][0]);

        $this->assertSame('circle-pattern.png', $response['files'][0]['name']);
        $this->assertSame('/media/original/circle-pattern.png', $response['files'][0]['url']);
        $this->assertSame(62563, $response['files'][0]['size']);
        $this->assertSame('image/png', $response['files'][0]['type']);
        $this->assertSame('/media/cache/joli-media-easy-admin/circle-pattern.png', $response['files'][0]['thumbnailUrl']);
        $this->assertSame('http://localhost/admin/media/show/circle-pattern.png', $response['files'][0]['link']);
    }

    public function testViewMode(): void
    {
        // test switching view mode between grid and list
        $this->client->followRedirects();
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore');

        $gridViewLink = $crawler->selectLink('Grid view');
        $this->assertStringContainsString('active', (string) $gridViewLink->attr('class')); // grid is default
        $this->assertSelectorCount(6, '.gallery-grid-item');
        $this->assertSelectorNotExists('.gallery-list-item');

        $listViewLink = $crawler->selectLink('List view');
        $this->assertStringNotContainsString('active', (string) $listViewLink->attr('class'));

        $crawler = $this->client->click($listViewLink->link());

        $listViewLink = $crawler->selectLink('List view');
        $this->assertStringContainsString('active', (string) $listViewLink->attr('class'));
        $this->assertSelectorNotExists('.gallery-grid-item');
        $this->assertSelectorCount(6, '.gallery-list-item');

        $gridViewLink = $crawler->selectLink('Grid view');
        $this->assertStringNotContainsString('active', (string) $gridViewLink->attr('class'));

        $crawler = $this->client->click($gridViewLink->link()); // back to grid

        $this->assertStringContainsString('active', (string) $crawler->selectLink('Grid view')->attr('class'));
        $this->assertSelectorCount(6, '.gallery-grid-item');
        $this->assertSelectorNotExists('.gallery-list-item');

        // test the view mode inside a subfolder
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore/sub/folder');
        $gridViewLink = $crawler->selectLink('Grid view');
        $this->assertStringContainsString('active', (string) $gridViewLink->attr('class')); // grid is default
        $this->assertSelectorCount(3, '.gallery-grid-item');
        $this->assertSelectorNotExists('.gallery-list-item');

        $listViewLink = $crawler->selectLink('List view');
        $this->assertStringNotContainsString('active', (string) $listViewLink->attr('class'));

        $crawler = $this->client->click($listViewLink->link());

        $listViewLink = $crawler->selectLink('List view');
        $this->assertStringContainsString('active', (string) $listViewLink->attr('class'));
        $this->assertSelectorNotExists('.gallery-grid-item');
        $this->assertSelectorCount(3, '.gallery-list-item');
    }

    public function testExploringAFileRedirectsToItsShowPage(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/media/explore/sub/folder/circle-pattern.png');
        $this->assertResponseRedirects('http://localhost/admin/media/show/sub/folder/circle-pattern.png');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    public function testExploringAMissingDirectoryShowsAnEmptyFolder(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore/does-not-exist');
        $this->assertResponseIsSuccessful();

        $this->assertSelectorExists('.gallery');
        $this->assertCount(0, $crawler->filter('ul.gallery-grid--folders .gallery-grid-item:not(.gallery-grid-item--back)'));
        $this->assertCount(0, $crawler->filter('ul.gallery-grid--files .gallery-grid-item'));
    }

    public function testTheMediaLibraryRootRedirectsToTheExplorer(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/media');
        $this->assertResponseRedirects('http://localhost/admin/media/explore');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.gallery');
    }

    public function testMediaPickerButton(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/page/new');
        $this->assertResponseIsSuccessful();

        // the folder to open is only known client-side, so the picker URL carries a
        // placeholder which the JavaScript replaces with the folder to browse
        $pickerUrl = $crawler->filter('a[data-component="media-choice-edit"]')->first()->attr('href');
        $this->assertIsString($pickerUrl);
        $this->assertStringEndsWith('/admin/media/choose-file/__FOLDER__', $pickerUrl);

        $this->client->request(Request::METHOD_GET, str_replace('__FOLDER__', 'sub/folder', $pickerUrl));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.breadcrumb-item.active', 'folder');
    }

    public function testTheTextEditorMediaPickerCarriesItsVariation(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/page/new');
        $this->assertResponseIsSuccessful();

        // the variation of the field wins over the one configured for the project
        $this->assertSame(
            'variation-large',
            $crawler->filter('#modal-media-choice_Page_body')->attr('data-variation'),
        );

        // a field without variation falls back to the one configured for the project
        $this->assertSame(
            'variation-standard',
            $crawler->filter('#modal-media-choice_Page_summary')->attr('data-variation'),
        );
    }

    public function testTheMediaPickerRendersTheRequestedVariation(): void
    {
        // without a variation, picking a media inserts the original one
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file/sub/folder');
        $this->assertResponseIsSuccessful();
        $template = (string) $this->findInGalleryFromName($crawler, 'circle-pattern.png')->attr('data-media-original-template');
        $this->assertStringContainsString('/media/original/sub/folder/circle-pattern.png', $template);

        // when a variation is requested, its markup is inserted instead
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file/sub/folder?variation=variation-large');
        $this->assertResponseIsSuccessful();
        $template = (string) $this->findInGalleryFromName($crawler, 'circle-pattern.png')->attr('data-media-original-template');
        $this->assertStringNotContainsString('/media/original/sub/folder/circle-pattern.png', $template);
        $this->assertStringContainsString('variation-large', $template);

        // media which cannot be declined in this variation keep their original markup
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?variation=variation-large');
        $this->assertResponseIsSuccessful();
        $template = (string) $this->findInGalleryFromName($crawler, 'default.pdf')->attr('data-media-original-template');
        $this->assertStringContainsString('/media/original/default.pdf', $template);

        // an undefined variation is a configuration error
        $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?variation=nope');
        $this->assertResponseStatusCodeSame(400);
    }

    public function testSearchFormDisplay(): void
    {
        // the choose media modal has a toggable search panel
        $this->client->request(Request::METHOD_GET, '/admin/media/choose-file');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-component="search"]');
        $this->assertSelectorExists('.search-container [data-component="media-search-input"]');

        // the media library has an always visible search bar next to the breadcrumb
        $this->client->request(Request::METHOD_GET, '/admin/media/explore');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-component="search"]');
        $this->assertSelectorNotExists('[data-component="media-search-input"]');
        $this->assertSelectorExists('form[data-component="media-search"] input[name="query"]');
        // with pretty URLs, searching only needs to submit the query to the current URL
        $this->assertSelectorNotExists('form[data-component="media-search"] input[name="routeName"]');

        // the folder picker modal has no JS support for the search form, it must not be displayed there
        $this->client->request(Request::METHOD_GET, '/admin/media/choose-directory');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-component="search"]');
        $this->assertSelectorNotExists('[data-component="media-search-input"]');
    }

    public function testSearch(): void
    {
        // matches both directories and medias, recursively
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?query=deep');
        $this->assertResponseIsSuccessful();
        $this->assertSame('deep', $crawler->filter('[data-component="media-search-input"]')->attr('value'));
        $this->assertSelectorCount(1, 'ul.gallery-grid--folders .gallery-grid-item');
        $this->assertSelectorTextContains('ul.gallery-grid--folders .gallery-grid-item__name', 'deep');
        $this->assertSelectorCount(1, 'ul.gallery-grid--files .gallery-grid-item');
        $this->assertSame('sub/folder/deep/test.txt', $crawler->filter('ul.gallery-grid--files .gallery-grid-item__link')->attr('data-media-url'));

        // the search is case-insensitive
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?query=DEEP');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(1, 'ul.gallery-grid--folders .gallery-grid-item');
        $this->assertSelectorCount(1, 'ul.gallery-grid--files .gallery-grid-item');
        $this->assertSame('sub/folder/deep/test.txt', $crawler->filter('ul.gallery-grid--files .gallery-grid-item__link')->attr('data-media-url'));

        // the search is scoped to the current directory
        $this->client->request(Request::METHOD_GET, '/admin/media/choose-file/sub?query=circle');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(1, 'ul.gallery-grid--files .gallery-grid-item');

        $this->client->request(Request::METHOD_GET, '/admin/media/choose-file/not_used?query=circle');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(0, 'ul.gallery-grid--files .gallery-grid-item');

        // a search without any match displays empty results
        $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?query=doesnotexist');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(0, 'ul.gallery-grid--folders .gallery-grid-item');
        $this->assertSelectorCount(0, 'ul.gallery-grid--files .gallery-grid-item');
    }

    public function testSearchFindsAMediaByItsTitle(): void
    {
        $this->storeSearchMetadata(self::METADATA_PATH, 'Naïma Moutchou lors de sa visite au CHU de Guadeloupe');

        $this->assertSame([self::METADATA_PATH], $this->searchFiles('moutchou chu'));
        $this->assertSame([self::METADATA_PATH], $this->searchFiles('Guadeloupe'));
    }

    public function testSearchCombinesTitleAndOtherMetadata(): void
    {
        $this->storeSearchMetadata(self::METADATA_PATH, 'Naïma Moutchou au CHU', 'Les Abymes');

        $this->assertSame([self::METADATA_PATH], $this->searchFiles('Moutchou Abymes'));
        $this->assertSame([], $this->searchFiles('Moutchou Martinique'));
    }

    public function testSearchRanksTitleMatchesFirst(): void
    {
        $this->storeSearchMetadata(self::OTHER_PATH, 'A circle of friends');

        $files = $this->searchFiles('circle');

        $this->assertSame(self::OTHER_PATH, $files[0]);
        $this->assertContains(self::METADATA_PATH, $files);
    }

    public function testSearchStillMatchesThePathOfAMediaWithoutMetadata(): void
    {
        $this->storeSearchMetadata(self::METADATA_PATH, 'Something else');

        $this->assertSame(['sub/folder/deep/test.txt'], $this->searchFiles('deep'));
    }

    public function testSearchIsAccentAndCaseInsensitive(): void
    {
        $this->storeSearchMetadata(self::METADATA_PATH, 'L’Hôpital de Pointe-à-Pitre');

        $this->assertSame([self::METADATA_PATH], $this->searchFiles('HOPITAL pointe a pitre'));
        $this->assertSame([self::METADATA_PATH], $this->searchFiles("l'hôpital"));
    }

    public function testSearchWithinATagLooksIntoTheMetadata(): void
    {
        $this->storeSearchMetadata(self::METADATA_PATH, 'Naïma Moutchou', null, ['sport']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?tag=sport&query=moutchou');
        $this->assertResponseIsSuccessful();
        $this->assertSame([self::METADATA_PATH], $crawler->filter('ul.gallery-grid--files .gallery-grid-item__link')
            ->each(static fn (Crawler $node): string => (string) $node->attr('data-media-url')));
    }

    public function testTheListShowsTheTitle(): void
    {
        $this->storeSearchMetadata(self::METADATA_PATH, 'Naïma Moutchou au CHU');

        foreach (['explore', 'choose-file'] as $action) {
            foreach (['grid', 'list'] as $viewMode) {
                $this->setViewMode($viewMode);
                $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/' . $action . '/sub/folder');
                $this->assertResponseIsSuccessful();

                $item = $crawler->filter('[data-media-title]');
                $this->assertCount(1, $item, $action . ' ' . $viewMode);
                $this->assertSame('Naïma Moutchou au CHU', trim($item->text()));
                $this->assertSame('circle-pattern.png', trim($item->siblings()->filter('[data-media-filename]')->text()));
            }
        }

        $this->setViewMode(null);
    }

    public function testTheShowPageShowsTheTitleAndTheUploadFacts(): void
    {
        $metadata = new MediaMetadata('default', self::METADATA_PATH);
        $metadata->setTitle('Naïma Moutchou au CHU');
        $metadata->recordUpload('WhatsApp Image 2026-12-02 at 10.32.14.png', 'jane@example.com', new \DateTimeImmutable('2026-12-07 10:32:00'));
        $storage = static::getContainer()->get('test.joli_media.metadata.storage');
        \assert($storage instanceof MetadataStorageInterface);
        $storage->save($metadata);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $this->assertResponseIsSuccessful();

        $this->assertSelectorTextContains('[data-media-title]', 'Naïma Moutchou au CHU');
        $this->assertSelectorTextContains('h1', 'Naïma Moutchou au CHU');
        $this->assertSelectorTextContains('[data-media-original-name]', 'WhatsApp Image 2026-12-02 at 10.32.14.png');
        $this->assertSelectorTextContains('[data-media-uploaded-by]', 'jane@example.com');
        $this->assertSelectorTextContains('[data-media-uploaded-at]', '2026-12-07 10:32');
    }

    public function testTheShowPageWithoutMetadataHasNoUploadFacts(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/media/show/' . self::METADATA_PATH);
        $this->assertResponseIsSuccessful();

        $this->assertSelectorNotExists('[data-media-title]');
        $this->assertSelectorNotExists('[data-media-original-name]');
    }

    public function testSearchResultsAreSorted(): void
    {
        // recursive listings are not sorted by the storage, the controller must
        // sort them to guarantee a stable pagination
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?query=pdf');
        $this->assertResponseIsSuccessful();

        $paths = $crawler->filter('ul.gallery-grid--files .gallery-grid-item__link')
            ->each(static fn (Crawler $node): string => (string) $node->attr('data-media-url'))
        ;
        $this->assertSame([
            'default.pdf',
            'not_used/default.pdf',
            'restrict.pdf',
            'set_null.pdf',
        ], $paths);
    }

    public function testSearchWithAnOutOfRangePageNumber(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?query=pdf&page=1');
        $this->assertResponseIsSuccessful();

        $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?query=pdf&page=2');
        $this->assertResponseStatusCodeSame(400);
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        $service = static::getContainer()->get($id);
        $this->assertInstanceOf($class, $service);

        return $service;
    }

    private function assertStoredMetadataIsUnchanged(): void
    {
        // anything left dirty in the entity manager would be written by this flush
        $this->service('doctrine', ManagerRegistry::class)->getManager()->flush();

        $metadata = $this->getMetadata();
        $this->assertSame('Stored alt', $metadata?->getAlt());
        $this->assertSame('Stored caption', $metadata->getCaption());
        $this->assertSame('Stored copyright', $metadata->getCopyright());
        $this->assertSame(['stored'], $metadata->getTags());
    }

    private function getMetadataOf(string $path): ?MediaMetadata
    {
        $provider = static::getContainer()->get('joli_media.metadata.provider');
        \assert($provider instanceof MetadataProvider);
        $provider->reset();

        return $provider->get($path, 'default');
    }

    private function getMetadata(): ?MediaMetadata
    {
        $provider = static::getContainer()->get('joli_media.metadata.provider');
        \assert($provider instanceof MetadataProvider);
        $provider->reset();

        return $provider->get(self::METADATA_PATH, 'default');
    }

    /**
     * @param list<string> $tags
     */
    private function saveMetadata(string $alt, string $caption, string $copyright, array $tags): void
    {
        $metadata = new MediaMetadata('default', self::METADATA_PATH);
        $metadata->setAlt($alt);
        $metadata->setCaption($caption);
        $metadata->setCopyright($copyright);
        $metadata->setTags($tags);

        $storage = static::getContainer()->get('test.joli_media.metadata.storage');
        \assert($storage instanceof MetadataStorageInterface);
        $storage->save($metadata);
    }

    /**
     * @param list<string> $tags
     */
    private function storeSearchMetadata(string $path, string $title, ?string $caption = null, array $tags = []): void
    {
        $metadata = new MediaMetadata('default', $path);
        $metadata->setTitle($title);
        $metadata->setCaption($caption);
        $metadata->setTags($tags);

        $storage = static::getContainer()->get('test.joli_media.metadata.storage');
        \assert($storage instanceof MetadataStorageInterface);
        $storage->save($metadata);
    }

    /**
     * @return list<string> the paths of the media found, in their order
     */
    private function searchFiles(string $query): array
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/choose-file?' . http_build_query(['query' => $query]));
        $this->assertResponseIsSuccessful();

        return $crawler->filter('ul.gallery-grid--files .gallery-grid-item__link')
            ->each(static fn (Crawler $node): string => (string) $node->attr('data-media-url'))
        ;
    }

    /**
     * @return array<string, mixed> the uploaded file, as described by the JSON response
     */
    private function uploadFile(string $directory, string $name): array
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media/explore/' . $directory);
        $form = $crawler->filter('form[name="upload"]')->form();

        $tmpFile = tempnam(sys_get_temp_dir(), 'upload-test');
        copy(__DIR__ . '/../../../../fixtures/circle-pattern.png', $tmpFile);

        $this->client->request($form->getMethod(), $form->getUri(), $form->getPhpValues(), [
            'upload' => ['file' => new UploadedFile($tmpFile, $name, 'image/png', null, true)],
        ]);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        \assert(\is_array($response) && \is_array($response['files'][0] ?? null));

        return $response['files'][0];
    }

    private function setViewMode(?string $mode): void
    {
        // the view mode lives in the session: switch it through the redirecting URL
        $this->client->request(Request::METHOD_GET, '/admin/media/explore?view_mode=' . ($mode ?? 'grid'));
    }

    private function findMediaNode(Crawler $crawler, string $name): Crawler
    {
        $grid = $this->findInGalleryFromName($crawler, $name);
        if (\count($grid) > 0) {
            return $grid;
        }

        return $crawler->filter('table.gallery-list .gallery-list-item')
            ->reduce(static fn (Crawler $node): bool => $node->filter('.gallery-list-item__name')->count() > 0 && str_contains($node->filter('.gallery-list-item__name')->text(), $name))
        ;
    }

    /**
     * Replaces the controller by one with other metadata fields and, optionally, another page size and another manager.
     *
     * @param list<string> $fields
     */
    private function useController(array $fields, ?int $paginationSize = null, ?MetadataManager $metadataManager = null): void
    {
        $container = static::getContainer();
        $config = $this->service('joli_media_easy_admin.config', Config::class);

        if (null !== $paginationSize) {
            $reflection = new \ReflectionClass($config);
            $parent = $reflection->getParentClass();
            \assert($parent instanceof \ReflectionClass);
            $read = static fn (string $name): mixed => $parent->getProperty($name)->getValue($config);
            $config = new Config(
                $read('translator'),
                $read('visibility'),
                $read('acceptedFiles'),
                $read('maxFileSize'),
                $read('maxFiles'),
                $paginationSize,
            );
        }

        $controller = new MediaAdminController(
            $this->service('joli_media.library_container', LibraryContainer::class),
            $config,
            $this->service('joli_media.resolver', Resolver::class),
            $this->service('joli_media.converter', Converter::class),
            $this->service('translator', TranslatorInterface::class),
            $this->service('twig', Environment::class),
            $this->service('form.factory', FormFactoryInterface::class),
            $this->service('joli_media_easy_admin.router', MediaAdminRouter::class),
            $this->service('joli_media_easy_admin.paginator', MediaPaginator::class),
            $this->service('joli_media_easy_admin.asset.registrar', AssetRegistrar::class),
            $this->service('security.authorization_checker', AuthorizationCheckerInterface::class),
            $this->service('joli_media.metadata.provider', MetadataProvider::class),
            $metadataManager,
            $this->service('test.joli_media.metadata.storage', MetadataStorageInterface::class),
            $fields,
        );
        $controller->setContainer($this->service('service_container', ContainerInterface::class));

        $container->set('joli_media_easy_admin.controller.admin', $controller);
    }

    private function findInGalleryFromName(Crawler $crawler, string $name): Crawler
    {
        return $crawler->filter('ul.gallery-grid--files .gallery-grid-item__link')
            ->reduce(static fn (Crawler $node): bool => str_contains($node->filter('.gallery-grid-item__name')->text(), $name))
        ;
    }
}
