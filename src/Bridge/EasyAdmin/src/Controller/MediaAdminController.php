<?php

namespace JoliCode\MediaBundle\Bridge\EasyAdmin\Controller;

use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Asset\AssetRegistrar;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Config\Config;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Paginator\MediaPaginator;
use JoliCode\MediaBundle\Bridge\EasyAdmin\Router\MediaAdminRouter;
use JoliCode\MediaBundle\Bridge\Form\Type\CreateDirectoryType;
use JoliCode\MediaBundle\Bridge\Form\Type\DeleteDirectoryType;
use JoliCode\MediaBundle\Bridge\Form\Type\DeleteType;
use JoliCode\MediaBundle\Bridge\Form\Type\MetadataTitleType;
use JoliCode\MediaBundle\Bridge\Form\Type\MetadataType;
use JoliCode\MediaBundle\Bridge\Form\Type\MoveType;
use JoliCode\MediaBundle\Bridge\Form\Type\RenameDirectoryType;
use JoliCode\MediaBundle\Bridge\Form\Type\RenameType;
use JoliCode\MediaBundle\Bridge\Form\Type\UploadType;
use JoliCode\MediaBundle\Bridge\Security\Voter\AdminAction;
use JoliCode\MediaBundle\Conversion\Converter;
use JoliCode\MediaBundle\Exception\ForbiddenPathException;
use JoliCode\MediaBundle\Exception\MediaInUseException;
use JoliCode\MediaBundle\Exception\UnprocessableMediaException;
use JoliCode\MediaBundle\Library\Library;
use JoliCode\MediaBundle\Library\LibraryContainer;
use JoliCode\MediaBundle\Metadata\MetadataField;
use JoliCode\MediaBundle\Metadata\MetadataManager;
use JoliCode\MediaBundle\Metadata\MetadataProvider;
use JoliCode\MediaBundle\Metadata\Model\MediaMetadata;
use JoliCode\MediaBundle\Metadata\Search\MediaSearchQuery;
use JoliCode\MediaBundle\Metadata\Storage\MetadataStorageInterface;
use JoliCode\MediaBundle\Model\Media;
use JoliCode\MediaBundle\Model\MediaVariation;
use JoliCode\MediaBundle\Resolver\Resolver;
use JoliCode\MediaBundle\Storage\OriginalStorage;
use JoliCode\MediaBundle\Usage\MediaUsage;
use JoliCode\MediaBundle\Usage\MediaUsageFinder;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToWriteFile;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\File\Exception\UploadException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

#[Route(name: 'joli_media_easy_admin_')]
#[AdminRoute(path: '/' . MediaAdminController::PATH_PREFIX_PLACEHOLDER, name: 'joli_media')]
class MediaAdminController extends AbstractController
{
    /**
     * The path prefix of the media library is configurable, but the #[AdminRoute]
     * attribute can only hold a static value: this placeholder is substituted with
     * the configured prefix by the MediaAdminRouteLoader.
     */
    public const PATH_PREFIX_PLACEHOLDER = '__joli_media_path_prefix__';

    /**
     * The number of the "Usages" tab of the media page (the "Metadata" tab being the third one).
     */
    public const USAGES_TAB = 4;

    /**
     * The number of usages listed on the page of a media and in the message of a refused deletion.
     */
    public const USAGES_LIMIT = 50;

    public function __construct(
        private readonly LibraryContainer $libraries,
        private readonly Config $config,
        private readonly Resolver $resolver,
        private readonly Converter $converter,
        private readonly TranslatorInterface $translator,
        private readonly Environment $twig,
        private readonly FormFactoryInterface $formFactory,
        private readonly MediaAdminRouter $mediaAdminRouter,
        private readonly MediaPaginator $mediaPaginator,
        private readonly AssetRegistrar $assetRegistrar,
        private readonly ?AuthorizationCheckerInterface $authorizationChecker = null,
        private readonly ?MetadataProvider $metadataProvider = null,
        private readonly ?MetadataManager $metadataManager = null,
        private readonly ?MetadataStorageInterface $metadataStorage = null,
        /** @var list<string> */
        private readonly array $metadataFields = [],
        private readonly ?LoggerInterface $logger = null,
        private readonly ?MediaUsageFinder $usageFinder = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
    ) {
    }

    #[Route(path: '/create-directory', name: 'create_directory', methods: [Request::METHOD_POST])]
    #[AdminRoute(path: '/create-directory', name: 'create_directory', options: ['methods' => [Request::METHOD_POST]])]
    public function createDirectory(Request $request): RedirectResponse
    {
        $this->denyAccessUnlessGranted(AdminAction::CREATE_DIRECTORY, new AdminAction(
            libraryName: $this->getLibrary()->getName(),
        ));

        $directory = null;
        $form = $this->createCreateDirectoryForm();
        $form->handleRequest($request);

        if (!$form->isSubmitted()) {
            throw new \InvalidArgumentException('The directory form is not submitted');
        }

        if ($form->isValid()) {
            $parentDirectory = $form->get('parentDirectory')->getData();
            $directory = $form->get('directory')->getData();

            $this->denyAccessUnlessGranted(AdminAction::CREATE_DIRECTORY, new AdminAction(
                libraryName: $this->getLibrary()->getName(),
                path: $parentDirectory,
                to: $directory,
            ));

            if ('' !== $parentDirectory) {
                $directory = \sprintf('%s/%s', $parentDirectory, $directory);
            }

            try {
                $this->getOriginalStorage()->createDirectory($directory);
                $this->addFlash(
                    'success',
                    $this->translator->trans(
                        'directory.created_success',
                        ['%directory%' => $directory],
                        'JoliMediaEasyAdminBundle',
                    )
                );
            } catch (\Exception $e) {
                $directory = $form->get('parentDirectory')->getData() ?? '';
                $this->addFlash(
                    'danger',
                    $this->translator->trans(
                        'directory.created_failure', [
                            '%directory%' => $form->get('directory')->getData(),
                            '%error%' => $e->getMessage(),
                        ], 'JoliMediaEasyAdminBundle',
                    )
                );
            }
        } else {
            $directory = $form->get('parentDirectory')->getData() ?? '';
            $this->addFlash(
                'danger',
                $this->translator->trans(
                    'directory.created_failure', [
                        '%directory%' => $form->get('directory')->getData(),
                        '%error%' => $form->getErrors(true, false),
                    ], 'JoliMediaEasyAdminBundle',
                )
            );
        }

        $intent = match ($form->get('intent')->getData()) {
            'choose' => 'choose',
            'choose_directory' => 'chooseDirectory',
            default => 'explore',
        };

        return $this->redirect($this->mediaAdminRouter->generateUrl(
            $intent,
            ['key' => (string) $directory],
        ));
    }

    #[Route(path: '/delete', name: 'delete', methods: [Request::METHOD_POST])]
    #[AdminRoute(path: '/delete', name: 'delete', options: ['methods' => [Request::METHOD_POST]])]
    public function delete(Request $request): RedirectResponse
    {
        $key = null;
        $form = $this->createDeleteForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $key = Resolver::normalizePath($form->get('path')->getData());

            $this->denyAccessUnlessGranted(AdminAction::DELETE, new AdminAction(
                libraryName: $this->getLibrary()->getName(),
                path: $key,
            ));

            // Remove the media and the cache files
            try {
                $this->getOriginalStorage()->delete($key);
            } catch (ForbiddenPathException) {
                $this->addFlash(
                    'danger',
                    $this->translator->trans(
                        'media.error.forbidden',
                        ['%media%' => $key],
                        'JoliMediaEasyAdminBundle'
                    )
                );

                return $this->redirect($this->mediaAdminRouter->generateUrl(
                    'explore',
                    ['key' => ''],
                ));
            } catch (MediaInUseException $e) {
                $this->addFlash('danger', $this->createInUseMessage($e));

                return $this->redirect($this->mediaAdminRouter->generateUrl(
                    'show',
                    ['key' => $key] + ($this->usageFinder instanceof MediaUsageFinder ? ['_tab' => self::USAGES_TAB] : []),
                ));
            }

            $this->getLibrary()->deleteAllVariations($key);

            $this->addFlash(
                'success',
                $this->translator->trans(
                    'media.deleted_success',
                    ['%media%' => $key],
                    'JoliMediaEasyAdminBundle'
                )
            );
        }

        return $this->redirect($this->mediaAdminRouter->generateUrl(
            'explore',
            ['key' => $this->getParentKey((string) $key)],
        ));
    }

    #[Route(path: '/delete-directory', name: 'delete_directory', methods: [Request::METHOD_POST])]
    #[AdminRoute(path: '/delete-directory', name: 'delete_directory', options: ['methods' => [Request::METHOD_POST]])]
    public function deleteDirectory(Request $request): RedirectResponse
    {
        $key = null;
        $form = $this->createDeleteDirectoryForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $key = Resolver::normalizePath($form->get('path')->getData());

            $this->denyAccessUnlessGranted(AdminAction::DELETE_DIRECTORY, new AdminAction(
                libraryName: $this->getLibrary()->getName(),
                path: $key,
            ));

            try {
                $this->getOriginalStorage()->deleteDirectory($key);
            } catch (ForbiddenPathException) {
                $this->addFlash(
                    'danger',
                    $this->translator->trans(
                        'directory.forbidden',
                        ['%directory%' => $key],
                        'JoliMediaEasyAdminBundle'
                    )
                );

                return $this->redirect($this->mediaAdminRouter->generateUrl(
                    'explore',
                    ['key' => ''],
                ));
            } catch (MediaInUseException $e) {
                $this->addFlash('danger', $this->createInUseMessage($e));

                return $this->redirect($this->mediaAdminRouter->generateUrl(
                    'explore',
                    ['key' => $key],
                ));
            }

            $this->addFlash(
                'success',
                $this->translator->trans(
                    'directory.deleted_success',
                    ['%directory%' => $key],
                    'JoliMediaEasyAdminBundle'
                )
            );
        }

        return $this->redirect($this->mediaAdminRouter->generateUrl(
            'explore',
            ['key' => $this->getParentKey((string) $key)],
        ));
    }

    /**
     * The media library has no landing page of its own: its root path redirects to the
     * media explorer, so that eg. "/admin/media" is a usable entry point.
     */
    #[AdminRoute(path: '', name: 'index', options: ['methods' => [Request::METHOD_GET]])]
    public function index(): RedirectResponse
    {
        return $this->redirect($this->mediaAdminRouter->generateUrl('explore'));
    }

    #[Route(path: '/explore/{key}', name: 'explore', requirements: ['key' => '.*'], methods: [Request::METHOD_GET])]
    #[AdminRoute(path: '/explore/{key}', name: 'explore', options: ['defaults' => ['key' => ''], 'requirements' => ['key' => '.*'], 'methods' => [Request::METHOD_GET]])]
    public function explore(AdminContext $adminContext, Request $request, string $key = ''): Response
    {
        return $this->renderList($adminContext, $request, 'explore', $key);
    }

    #[Route(path: '/choose-file/{key}', name: 'choose', requirements: ['key' => '.*'], methods: [Request::METHOD_GET])]
    #[AdminRoute(path: '/choose-file/{key}', name: 'choose', options: ['defaults' => ['key' => ''], 'requirements' => ['key' => '.*'], 'methods' => [Request::METHOD_GET]])]
    public function choose(AdminContext $adminContext, Request $request, string $key = ''): Response
    {
        return $this->renderList($adminContext, $request, 'choose', $key);
    }

    #[Route(path: '/choose-directory/{key}', name: 'choose_directory', requirements: ['key' => '.*'], methods: [Request::METHOD_GET])]
    #[AdminRoute(path: '/choose-directory/{key}', name: 'choose_directory', options: ['defaults' => ['key' => ''], 'requirements' => ['key' => '.*'], 'methods' => [Request::METHOD_GET]])]
    public function chooseDirectory(AdminContext $adminContext, Request $request, string $key = ''): Response
    {
        return $this->renderList($adminContext, $request, 'chooseDirectory', $key);
    }

    #[Route(path: '/move', name: 'move', methods: [Request::METHOD_POST])]
    #[AdminRoute(path: '/move', name: 'move', options: ['methods' => [Request::METHOD_POST]])]
    public function move(Request $request): RedirectResponse
    {
        $form = $this->createMoveFileForm();
        $form->handleRequest($request);

        if (!$form->isSubmitted()) {
            throw new \InvalidArgumentException('The move form is not submitted');
        }

        $from = Resolver::normalizePath($form->get('from')->getData());
        $to = Resolver::normalizePath($form->get('to')->getData() ?? '');

        $this->denyAccessUnlessGranted(AdminAction::MOVE, new AdminAction(
            libraryName: $this->getLibrary()->getName(),
            path: $from,
            to: $to,
        ));

        if ($form->isValid()) {
            try {
                $target = \sprintf('%s/%s', $to, basename($from));
                $this->getOriginalStorage()->move($from, $target);
                $this->addFlash(
                    'success',
                    $this->translator->trans(
                        'media.move_success',
                        ['%from%' => $from, '%to%' => $target],
                        'JoliMediaEasyAdminBundle',
                    )
                );

                return $this->redirect($this->mediaAdminRouter->generateUrl(
                    'show',
                    ['key' => $target],
                ));
            } catch (\Exception $e) {
                $error = $e->getMessage();
            }
        } else {
            $error = $form->getErrors(true, false);
        }

        $this->addFlash(
            'danger',
            $this->translator->trans(
                'media.move_failure', [
                    '%from%' => $from,
                    '%to%' => $to,
                    '%error%' => $error,
                ], 'JoliMediaEasyAdminBundle',
            )
        );

        return $this->redirect($this->mediaAdminRouter->generateUrl(
            'show',
            ['key' => $from],
        ));
    }

    #[Route(path: '/regenerate/{variation}/{key}', name: 'regenerate_variation', requirements: ['key' => '.+'], methods: [Request::METHOD_GET])]
    #[AdminRoute(path: '/regenerate/{variation}/{key}', name: 'regenerate_variation', options: ['requirements' => ['key' => '.+'], 'methods' => [Request::METHOD_GET]])]
    public function regenerateVariation(string $key, string $variation): RedirectResponse
    {
        $this->denyAccessUnlessGranted(AdminAction::REGENERATE_VARIATION, new AdminAction(
            libraryName: $this->getLibrary()->getName(),
            path: Resolver::normalizePath($key),
            variation: $variation,
        ));

        $media = $this->resolver->resolveMedia($key);
        $mediaVariation = $this->resolver->resolveMediaVariation($media, $variation, $this->getLibrary()->getName());

        if (!$mediaVariation instanceof MediaVariation) {
            $this->addFlash(
                'danger',
                $this->translator->trans(
                    'variation.regenerated_failure',
                    ['%variation%' => $variation, '%media%' => $media->getPath()],
                    'JoliMediaEasyAdminBundle'
                )
            );
        } else {
            try {
                $this->converter->convertMediaVariation($mediaVariation);
                $this->addFlash(
                    'success',
                    $this->translator->trans(
                        'variation.regenerated_success',
                        ['%variation%' => $variation, '%media%' => $media->getPath()],
                        'JoliMediaEasyAdminBundle'
                    )
                );
            } catch (UnprocessableMediaException) {
                $this->addFlash(
                    'danger',
                    $this->translator->trans(
                        'variation.regenerated_failure',
                        ['%variation%' => $variation, '%media%' => $media->getPath()],
                        'JoliMediaEasyAdminBundle'
                    )
                );
            }
        }

        return $this->redirect($this->mediaAdminRouter->generateUrl('show', [
            'key' => $key,
            '_tab' => 2,
        ]));
    }

    #[Route(path: '/rename-directory', name: 'rename_directory', methods: [Request::METHOD_POST])]
    #[AdminRoute(path: '/rename-directory', name: 'rename_directory', options: ['methods' => [Request::METHOD_POST]])]
    public function renameDirectory(Request $request): RedirectResponse
    {
        $form = $this->createRenameDirectoryForm();
        $form->handleRequest($request);

        if (!$form->isSubmitted()) {
            throw new \InvalidArgumentException('The rename directory form is not submitted');
        }

        $from = Resolver::normalizePath((string) $form->get('from')->getData());
        $to = Resolver::normalizePath($form->get('to')->getData());

        $this->denyAccessUnlessGranted(AdminAction::RENAME_DIRECTORY, new AdminAction(
            libraryName: $this->getLibrary()->getName(),
            path: $from,
            to: $to,
        ));

        if ($form->isValid()) {
            try {
                $target = $to;
                $parentDirectory = \dirname($from);

                if ('.' !== $parentDirectory) {
                    $target = \sprintf('%s/%s', $parentDirectory, $to);
                }

                $this->getOriginalStorage()->moveFolder($from, $target);
                $this->addFlash(
                    'success',
                    $this->translator->trans(
                        'directory.rename.success',
                        ['%from%' => $from, '%to%' => $to],
                        'JoliMediaEasyAdminBundle',
                    )
                );

                return $this->redirect($this->mediaAdminRouter->generateUrl(
                    'explore',
                    ['key' => $target],
                ));
            } catch (\Exception $e) {
                $error = $e->getMessage();
            }
        } else {
            $error = $form->getErrors(true, false);
        }

        $this->addFlash(
            'danger',
            $this->translator->trans(
                'directory.rename.failure', [
                    '%from%' => $from,
                    '%to%' => $to,
                    '%error%' => $error,
                ], 'JoliMediaEasyAdminBundle',
            )
        );

        return $this->redirect($this->mediaAdminRouter->generateUrl(
            'explore',
            ['key' => $from],
        ));
    }

    #[Route(path: '/show/{key}', name: 'show', requirements: ['key' => '.+'], methods: [Request::METHOD_GET, Request::METHOD_POST])]
    #[AdminRoute(path: '/show/{key}', name: 'show', options: ['requirements' => ['key' => '.+'], 'methods' => [Request::METHOD_GET, Request::METHOD_POST]])]
    public function show(AdminContext $adminContext, Request $request, string $key): Response
    {
        $this->denyAccessUnlessGranted(AdminAction::SHOW, new AdminAction(
            libraryName: $this->getLibrary()->getName(),
            path: Resolver::normalizePath($key),
        ));

        $media = $this->resolver->resolveMedia($key);
        $key = $media->getPath();
        $this->assetRegistrar->registerOn($adminContext);
        $query = $request->query->all();
        // with pretty URLs, the tab is a plain query parameter; otherwise it travels
        // through the EasyAdmin "routeParams" query parameter
        $displayedTab = (int) ($query['_tab'] ?? $query['routeParams']['_tab'] ?? 1);

        $renameFileForm = $this->createRenameFileForm($key);
        $renameFileForm->handleRequest($request);

        if ($renameFileForm->isSubmitted()) {
            $from = basename($key);
            $to = $renameFileForm->get('to')->getData();

            if ($renameFileForm->isValid()) {
                try {
                    $target = \sprintf('%s/%s', $media->getFolderPath(), $to);
                    $this->denyAccessUnlessGranted(AdminAction::MOVE, new AdminAction(
                        libraryName: $this->getLibrary()->getName(),
                        path: Resolver::normalizePath($key),
                        to: $target,
                    ));
                    $this->getOriginalStorage()->move($key, $target);
                    $this->addFlash(
                        'success',
                        $this->translator->trans(
                            'media.renamed_success',
                            ['%from%' => $from, '%to%' => $to],
                            'JoliMediaEasyAdminBundle',
                        )
                    );

                    return $this->redirect($this->mediaAdminRouter->generateUrl(
                        'show',
                        ['key' => $target],
                    ));
                } catch (\Exception $e) {
                    $error = $e->getMessage();
                }
            } else {
                $error = $renameFileForm->getErrors(true, false);
            }

            $this->addFlash(
                'danger',
                $this->translator->trans(
                    'media.renamed_failure', [
                        '%from%' => $from,
                        '%to%' => $to,
                        '%error%' => $error,
                    ], 'JoliMediaEasyAdminBundle',
                )
            );
        }

        $metadataForm = null;
        $metadataPathTooLong = false;
        $metadataTags = [];
        $metadataAvailable = $this->metadataProvider instanceof MetadataProvider && $this->metadataManager instanceof MetadataManager;
        $metadataAction = new AdminAction(
            libraryName: $this->getLibrary()->getName(),
            path: Resolver::normalizePath($key),
        );
        $metadataEnabled = $metadataAvailable && $this->isActionGranted(AdminAction::EDIT_METADATA, $metadataAction);

        if ($metadataAvailable && !$metadataEnabled && $request->isMethod(Request::METHOD_POST) && $request->request->has('metadata')) {
            // nothing is bound or read before the grant is checked
            $this->denyAccessUnlessGranted(AdminAction::EDIT_METADATA, $metadataAction);
        }

        if ($metadataEnabled) {
            if (mb_strlen($key) > MediaMetadata::PATH_MAX_LENGTH) {
                $metadataPathTooLong = true;
            } else {
                $metadataForm = $this->createMetadataForm($key);
                $metadataForm->handleRequest($request);

                if ($metadataForm->isSubmitted()) {
                    $displayedTab = 3;

                    if ($metadataForm->isValid()) {
                        try {
                            // the working copy is merged onto the stored metadata by the storage: the stored
                            // instance is never changed here, so a failed save leaves nothing unsaved behind
                            $this->metadataManager->save($metadataForm->getData());
                            $this->addFlash(
                                'success',
                                $this->translator->trans(
                                    'media.metadata.saved_success',
                                    ['%media%' => htmlspecialchars(basename($key))],
                                    'JoliMediaEasyAdminBundle',
                                )
                            );

                            return $this->redirect($this->mediaAdminRouter->generateUrl(
                                'show',
                                ['key' => $key, '_tab' => 3],
                            ));
                        } catch (\Exception $e) {
                            // the message may hold SQL or user input, and flashes are rendered raw
                            $this->logger?->error('Unable to save the metadata of the media "{media}".', ['media' => $key, 'exception' => $e]);
                        }
                    }

                    $this->addFlash(
                        'danger',
                        $this->translator->trans(
                            'media.metadata.saved_failure',
                            ['%media%' => htmlspecialchars(basename($key))],
                            'JoliMediaEasyAdminBundle',
                        )
                    );
                }

                if ($this->metadataStorage instanceof MetadataStorageInterface && \in_array('tags', $this->metadataFields, true)) {
                    $metadataTags = $this->metadataStorage->listTags($this->getLibrary()->getName(), 100);
                }
            }
        }

        if ($this->resolver->isMediaProcessable($media)) {
            $variations = $this->getLibrary()->getVariationContainer()->list();

            foreach ($variations as $variation) {
                if (!$this->config->isVisible('show_variations_list_admin_variations')
                    && (str_starts_with($variation->getName(), 'joli-media-easy-admin')
                        || str_starts_with($variation->getName(), 'joli-media-sonata-admin'))
                ) {
                    continue;
                }

                if ($variation->canBeAppliedTo($media)) {
                    $this->resolver->resolveMediaVariation($media, $variation, $this->getLibrary()->getName());
                }
            }
        }

        $hasVariationsTab = $this->config->isVisible('show_variations_list') && [] !== $media->getVariations();
        $displayedTab = match (true) {
            2 === $displayedTab && $hasVariationsTab => 2,
            3 === $displayedTab && $metadataEnabled => 3,
            self::USAGES_TAB === $displayedTab && $this->usageFinder instanceof MediaUsageFinder => self::USAGES_TAB,
            default => 1,
        };

        // one more than displayed, to know whether the list is truncated
        $usages = $this->usageFinder?->find($key, $this->getLibrary()->getName(), self::USAGES_LIMIT + 1);

        return new Response($this->twig->render('@JoliMediaEasyAdmin/show.html.twig', [
            'breadcrumb' => $this->generateBreadcrumb($key, 'explore'),
            'config' => $this->config,
            'delete_form' => $this->createDeleteForm($key)->createView(),
            'displayed_tab' => $displayedTab,
            'file' => $key,
            'media' => $media,
            'metadata_enabled' => $metadataEnabled,
            'metadata_form' => $metadataEnabled ? $metadataForm?->createView() : null,
            'metadata_path_too_long' => $metadataPathTooLong,
            'metadata_tags' => $metadataTags,
            'media_metadata' => $this->metadataProvider?->get($key, $this->getLibrary()->getName()),
            'media_tags' => $this->metadataProvider instanceof MetadataProvider && \in_array('tags', $this->metadataFields, true)
                ? ($this->metadataProvider->get($key, $this->getLibrary()->getName())?->getTags() ?? [])
                : [],
            'move_form' => $this->createMoveFileForm($key)->createView(),
            'rename_form' => $renameFileForm->createView(),
            'usages' => null === $usages ? null : \array_slice($usages, 0, self::USAGES_LIMIT),
            'usages_truncated' => null !== $usages && \count($usages) > self::USAGES_LIMIT,
        ]));
    }

    /**
     * Gives a title to a media: posted by the uploader, right after the upload of the media.
     */
    #[Route(path: '/metadata-title', name: 'metadata_title', methods: [Request::METHOD_POST])]
    #[AdminRoute(path: '/metadata-title', name: 'metadata_title', options: ['methods' => [Request::METHOD_POST]])]
    public function metadataTitle(Request $request): JsonResponse
    {
        if (!$this->metadataProvider instanceof MetadataProvider || !$this->metadataManager instanceof MetadataManager || !\in_array(MetadataField::Title->value, $this->metadataFields, true)) {
            throw $this->createNotFoundException('The title of the media is not enabled.');
        }

        $rawKey = $request->request->all('metadata_title')['key'] ?? null;

        // a malformed key, a key which leaves its folder or a path too long for the metadata is refused unresolved
        if (!\is_string($rawKey) || \in_array('..', explode('/', $rawKey), true) || mb_strlen(Resolver::normalizePath($rawKey)) > MediaMetadata::PATH_MAX_LENGTH) {
            return new JsonResponse(['error' => $this->translator->trans('media.metadata.title_failure', domain: 'JoliMediaEasyAdminBundle')], Response::HTTP_BAD_REQUEST);
        }

        $key = Resolver::normalizePath($rawKey);
        $libraryName = $this->getLibrary()->getName();

        // nothing is bound or read before the grant is checked
        $this->denyAccessUnlessGranted(AdminAction::EDIT_METADATA, new AdminAction(libraryName: $libraryName, path: $key));

        $form = $this->createMetadataTitleForm();
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return new JsonResponse(['error' => $this->translator->trans('media.metadata.title_failure', domain: 'JoliMediaEasyAdminBundle')], Response::HTTP_BAD_REQUEST);
        }

        if ('' === $key || !$this->getOriginalStorage()->has($key)) {
            throw $this->createNotFoundException(\sprintf('The media "%s" does not exist.', $key));
        }

        $title = $form->get('title')->getData();
        $metadata = new MediaMetadata($libraryName, $key);
        $stored = $this->metadataProvider->get($key, $libraryName);

        if ($stored instanceof MediaMetadata) {
            $metadata->copyFrom($stored);
        }

        $metadata->setTitle(\is_string($title) ? $title : null);
        $this->metadataManager->save($metadata);

        return new JsonResponse(['title' => $metadata->getTitle()]);
    }

    #[Route(path: '/upload', name: 'upload', methods: [Request::METHOD_POST])]
    #[AdminRoute(path: '/upload', name: 'upload', options: ['methods' => [Request::METHOD_POST]])]
    public function upload(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(AdminAction::UPLOAD, new AdminAction(
            libraryName: $this->getLibrary()->getName(),
        ));

        $form = $this->createUploadForm();
        $form->handleRequest($request);

        try {
            if (!$form->isSubmitted() || !$form->isValid()) {
                throw new UploadException($this->translator->trans('media.upload.error.invalid_form', domain: 'JoliMediaEasyAdminBundle'));
            }

            /** @var UploadedFile $uploadedFile */
            $uploadedFile = $form->get('file')->getData();
            $filename = $uploadedFile->getClientOriginalName();
            $key = \sprintf('%s/%s', $form->get('path')->getData(), $filename);
            $storage = $this->getOriginalStorage();

            $this->denyAccessUnlessGranted(AdminAction::UPLOAD, new AdminAction(
                libraryName: $this->getLibrary()->getName(),
                path: Resolver::normalizePath($key),
            ));

            if ($storage->has($key)) {
                throw new UploadException($this->translator->trans('media.upload.error.already_exists', ['%file%' => $filename], 'JoliMediaEasyAdminBundle'));
            }

            $media = $storage->createMedia($key, $uploadedFile->getContent());
            $this->recordUpload($media->getPath(), $filename);

            if (str_starts_with($media->getMimeType(), 'image/')) {
                $adminVariation = $this->getLibrary()->getVariation('joli_media_easy_admin');
                $thumbnailUrl = $media->createVariation($adminVariation)->getUrl();
            } else {
                $thumbnailUrl = null;
            }

            $size = $uploadedFile->getSize();
            $mime = $uploadedFile->getMimeType();

            // remove from temporary upload dir
            unlink($uploadedFile->getRealPath());

            return new JsonResponse([
                'files' => [[
                    'url' => $media->getUrl(),
                    'thumbnailUrl' => $thumbnailUrl,
                    'name' => $filename,
                    'size' => $size,
                    'type' => $mime,
                    'link' => $this->mediaAdminRouter->generateUrl('show', ['key' => $media->getPath()]),
                    'mediaUrl' => $media->getPath(),
                    'mediaFullUrl' => $media->getUrl(),
                    'mediaType' => $media->getFileType(),
                    'mediaFolder' => $media->getFolderPath(),
                    'mediaTemplate' => $this->twig->render('@JoliMediaEasyAdmin/_preview.html.twig', [
                        'media' => $media,
                        'className' => 'media-preview',
                    ]),
                    'mediaOriginalTemplate' => $this->twig->render('@JoliMediaEasyAdmin/_preview.html.twig', [
                        'media' => $media,
                        'variation' => false,
                    ]),
                    'mediaPreview' => $this->twig->render('@JoliMediaEasyAdmin/_as_image.html.twig', [
                        'media' => $media,
                    ]),
                ] + $this->titleOffer($media->getPath())],
            ]);
        } catch (UnableToWriteFile) {
            $message = $this->translator->trans('media.upload.error.unable_to_write_file', [
                '%file%' => $filename,
            ], 'JoliMediaEasyAdminBundle');
        } catch (UploadException $e) {
            $message = $e->getMessage();
        } catch (\Exception) {
            $message = $this->translator->trans('media.upload.error.default', domain: 'JoliMediaEasyAdminBundle');
        }

        return new JsonResponse([
            'error' => $message,
        ], Response::HTTP_BAD_REQUEST);
    }

    protected function denyAccessUnlessGranted(mixed $attribute, mixed $subject = null, string $message = 'Access Denied.'): void
    {
        if (!$this->authorizationChecker instanceof AuthorizationCheckerInterface) {
            return;
        }

        if (!$this->authorizationChecker->isGranted($attribute, $subject)) {
            $e = $this->createAccessDeniedException($message);
            $e->setAttributes([$attribute]);
            $e->setSubject($subject);

            throw $e;
        }
    }

    private function isActionGranted(string $attribute, mixed $subject): bool
    {
        return $this->authorizationChecker?->isGranted($attribute, $subject) ?? true;
    }

    /**
     * @param string $action the media library action being rendered: "explore", "choose" or "chooseDirectory"
     */
    private function renderList(AdminContext $adminContext, Request $request, string $action, string $key): Response
    {
        $this->assetRegistrar->registerOn($adminContext);

        // the tag filter needs the metadata storage and the "tags" field, and is ignored without them
        $tagFilterEnabled = $this->metadataStorage instanceof MetadataStorageInterface && \in_array('tags', $this->metadataFields, true) && 'chooseDirectory' !== $action;

        if ($request->query->get('view_mode')) {
            $request->getSession()->set('view_mode', $request->query->get('view_mode'));

            // the search and the tag filter survive a change of the view mode
            $keptQuery = array_filter(
                ['query' => $request->query->getString('query', ''), 'tag' => $tagFilterEnabled ? $request->query->getString('tag', '') : ''],
                static fn (string $value): bool => '' !== $value,
            );

            return $this->redirect($this->mediaAdminRouter->generateUrl($action, [
                'key' => $key,
            ], $keptQuery));
        }

        $currentKey = Resolver::normalizePath($key);
        $this->denyAccessUnlessGranted(AdminAction::LIST, new AdminAction(
            libraryName: $this->getLibrary()->getName(),
            path: $currentKey,
        ));

        $tag = $tagFilterEnabled ? trim($request->query->getString('tag', '')) : '';
        $hasTag = '' !== $tag;

        // the search is only supported by the explore view and the media picker modal
        $searchValue = 'chooseDirectory' !== $action
            ? $request->query->getString('query', '')
            : '';
        $searchQuery = new MediaSearchQuery($searchValue);
        $hasSearch = !$searchQuery->isEmpty();

        // the media picker of a TextEditorField asks for the markup of a given
        // variation, so that picking a media inserts this variation in the editor
        $insertVariationName = $request->query->getString('variation') ?: null;

        if (null !== $insertVariationName && !$this->getLibrary()->hasVariation($insertVariationName)) {
            throw new BadRequestException(\sprintf('The variation "%s" is not defined in the "%s" library.', $insertVariationName, $this->getLibrary()->getName()));
        }

        $insertVariation = null === $insertVariationName ? null : $this->getLibrary()->getVariation($insertVariationName);

        try {
            $this->getOriginalStorage()->assertPathIsNotTrash($currentKey);

            // exploring a file makes no sense: send the user to the page of that media
            if ('explore' === $action && '' !== $currentKey && $this->getOriginalStorage()->has($currentKey)) {
                return $this->redirect($this->mediaAdminRouter->generateUrl('show', ['key' => $currentKey]));
            }

            $dirFilter = null;
            if ($hasSearch) {
                $dirFilter = static fn (string $directory): bool => $searchQuery->matches($directory, null);
            }

            // a tag only applies to the media, the directories are not listed when filtering by tag
            $directories = $hasTag
                ? []
                : $this->getOriginalStorage()->listDirectories($currentKey, recursive: $hasSearch, filter: $dirFilter);
            natcasesort($directories);
        } catch (ForbiddenPathException|PathTraversalDetected|UnableToListContents) {
            $this->addFlash(
                'danger',
                $this->translator->trans(
                    'directory.list_failure',
                    ['%directory%' => $currentKey],
                    'JoliMediaEasyAdminBundle'
                ),
            );

            return $this->redirect($this->mediaAdminRouter->generateUrl($action, ['key' => '']));
        }

        $template = match ($action) {
            'choose' => 'choose',
            'chooseDirectory' => 'choose_directory',
            default => 'explore',
        };

        // a search looks into the metadata too: they are read once for the whole library
        $searchable = $hasSearch && $this->metadataStorage instanceof MetadataStorageInterface
            ? $this->metadataStorage->listSearchable($this->getLibrary()->getName())
            : [];
        $searchFilter = static fn (Media $media): bool => $searchQuery->matches($media->getPath(), $searchable[$media->getPath()] ?? null);

        // recursive listings are not sorted by default and depend on the storage
        // adapter's traversal order, which would make pagination unstable; the
        // results of a search come by relevance first (the title weighs the most)
        $scores = [];
        $score = static function (Media $media) use ($searchQuery, $searchable, &$scores): int {
            return $scores[$media->getPath()] ??= $searchQuery->score($media->getPath(), $searchable[$media->getPath()] ?? null);
        };
        $mediaSort = static fn (Media $a, Media $b): int => [$score($b), strtolower($a->getPath())] <=> [$score($a), strtolower($b->getPath())];

        try {
            if ($hasTag) {
                $paginatedMedias = $this->paginateTaggedMedias($tag, $currentKey, $hasSearch ? $searchFilter : null, $request->query->getInt('page', 1), $mediaSort);
            } else {
                $paginatedMedias = $this->getOriginalStorage()->listMediasPaginated(
                    $currentKey,
                    recursive: $hasSearch,
                    page: $request->query->getInt('page', 1),
                    perPage: $this->config->getPaginationSize(),
                    filter: $hasSearch ? $searchFilter : null,
                    sort: $hasSearch ? $mediaSort : null,
                );
            }
        } catch (\OutOfRangeException) {
            throw new BadRequestException('The requested page number is out of range.');
        }

        $paginator = $this->mediaPaginator->paginateMedias($paginatedMedias, $action, $currentKey, $searchValue, $tag);

        $metadataVariables = [];
        if ($this->metadataProvider instanceof MetadataProvider) {
            // one query for the whole page
            $metadataVariables = [
                'metadata' => $this->metadataProvider->getMany($paginator->getResults(), $this->getLibrary()->getName()),
                'metadata_alt_enabled' => \in_array('alt', $this->metadataFields, true),
            ];
        }

        return new Response($this->twig->render('@JoliMediaEasyAdmin/list.html.twig', $metadataVariables + [
            'action' => $action,
            'base_template' => \sprintf('@JoliMediaEasyAdmin/%s.html.twig', $template),
            'breadcrumb' => $this->generateBreadcrumb($currentKey, $action),
            'config' => $this->config,
            'create_directory_form' => $this->createCreateDirectoryForm($key, $template)->createView(),
            'create_media_form' => $this->createUploadForm($currentKey)->createView(),
            'current_key' => $currentKey,
            'delete_directory_form' => $this->createDeleteDirectoryForm($key)->createView(),
            'directories' => $directories,
            'insert_variation' => $insertVariation,
            'medias' => $paginator->getResults(),
            'paginator' => $paginator,
            'parent_key' => \dirname($currentKey),
            'rename_directory_form' => $this->createRenameDirectoryForm($key)->createView(),
            'search' => $searchValue,
            'search_active' => $hasSearch,
            'tag' => $tag,
        ]));
    }

    /**
     * Lists the medias of the library which carry the tag, below the given directory,
     * without listing the storage: only the tagged paths are looked at.
     *
     * @param (callable(Media): bool)|null $filter
     * @param callable(Media, Media): int  $sort
     *
     * @return array{items: array<Media>, total: int, page: int, perPage: int, totalPages: int}
     */
    private function paginateTaggedMedias(string $tag, string $currentKey, ?callable $filter, int $page, callable $sort): array
    {
        $prefix = '' === $currentKey || '.' === $currentKey ? '' : $currentKey . '/';
        $storage = $this->getOriginalStorage();
        $medias = [];

        foreach ($this->metadataStorage?->findPathsByTag($this->getLibrary()->getName(), $tag) ?? [] as $path) {
            if ('' !== $prefix && !str_starts_with($path, $prefix)) {
                continue;
            }

            // the metadata of a file deleted outside of JoliMedia may remain
            if (!$storage->has($path)) {
                continue;
            }

            $media = new Media($path, $storage);

            if (null !== $filter && !$filter($media)) {
                continue;
            }

            $medias[] = $media;
        }

        usort($medias, $sort);

        $perPage = $this->config->getPaginationSize();
        $total = \count($medias);
        $totalPages = max(1, (int) ceil($total / $perPage));

        if ($page < 1 || $page > $totalPages) {
            throw new \OutOfRangeException('The requested page number is out of range.');
        }

        return [
            'items' => \array_slice($medias, ($page - 1) * $perPage, $perPage),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => $totalPages,
        ];
    }

    private function createDeleteForm(?string $path = null): FormInterface
    {
        $form = $this->formFactory->create(DeleteType::class, null, [
            'action' => $this->mediaAdminRouter->generateUrl('delete'),
            'method' => Request::METHOD_POST,
            'translation_domain' => $this->config->getTranslationDomain(),
        ]);

        if (null !== $path) {
            $form->setData(['path' => $path]);
        }

        return $form;
    }

    private function createDeleteDirectoryForm(?string $path = null): FormInterface
    {
        $form = $this->formFactory->create(DeleteDirectoryType::class, null, [
            'action' => $this->mediaAdminRouter->generateUrl('deleteDirectory'),
            'method' => Request::METHOD_POST,
            'translation_domain' => $this->config->getTranslationDomain(),
        ]);

        if (null !== $path) {
            $form->setData(['path' => $path]);
        }

        return $form;
    }

    private function createCreateDirectoryForm(?string $parentPath = null, ?string $intent = null): FormInterface
    {
        $form = $this->formFactory->create(CreateDirectoryType::class, null, [
            'method' => Request::METHOD_POST,
            'translation_domain' => $this->config->getTranslationDomain(),
        ]);

        if (null !== $parentPath) {
            $form->setData(['parentDirectory' => $parentPath, 'intent' => $intent ?? 'explore']);
        }

        return $form;
    }

    /**
     * The form is bound to an unmanaged working copy, so that nothing reaches the
     * entity manager before the submission is granted and valid.
     */
    private function createMetadataForm(string $path): FormInterface
    {
        $libraryName = $this->getLibrary()->getName();
        $stored = $this->metadataProvider?->get($path, $libraryName);
        $copy = new MediaMetadata($libraryName, $path);

        if ($stored instanceof MediaMetadata) {
            $copy->copyFrom($stored);
        }

        return $this->formFactory->create(MetadataType::class, $copy, [
            'action' => $this->mediaAdminRouter->generateUrl('show', ['key' => $path]),
            'method' => Request::METHOD_POST,
            'translation_domain' => $this->config->getTranslationDomain(),
            'fields' => $this->metadataFields,
        ]);
    }

    private function createMoveFileForm(?string $path = null): FormInterface
    {
        $form = $this->formFactory->create(MoveType::class, null, [
            'action' => $this->mediaAdminRouter->generateUrl('move'),
            'method' => Request::METHOD_POST,
            'translation_domain' => $this->config->getTranslationDomain(),
        ]);

        if (null !== $path) {
            $form->setData(['from' => $path]);
        }

        return $form;
    }

    private function createRenameDirectoryForm(?string $path = null): FormInterface
    {
        $form = $this->formFactory->create(RenameDirectoryType::class, null, [
            'action' => $this->mediaAdminRouter->generateUrl('renameDirectory'),
            'method' => Request::METHOD_POST,
            'translation_domain' => $this->config->getTranslationDomain(),
        ]);

        if (null !== $path) {
            $form->setData([
                'from' => $path,
                'to' => basename($path),
            ]);
        }

        return $form;
    }

    private function createRenameFileForm(?string $path = null): FormInterface
    {
        $form = $this->formFactory->create(RenameType::class, null, [
            'action' => $this->mediaAdminRouter->generateUrl('show', ['key' => $path]),
            'method' => Request::METHOD_POST,
            'translation_domain' => $this->config->getTranslationDomain(),
        ]);

        if (null !== $path) {
            $form->setData([
                'to' => basename($path),
            ]);
        }

        return $form;
    }

    /**
     * Records the facts of the upload (original name, user, date) in the metadata of the media. A failure never fails
     * the upload: the file is stored already.
     */
    private function recordUpload(string $path, string $originalName): void
    {
        if (!$this->metadataProvider instanceof MetadataProvider || !$this->metadataManager instanceof MetadataManager) {
            return;
        }

        // the metadata of a path too long cannot be stored
        if (mb_strlen($path) > MediaMetadata::PATH_MAX_LENGTH) {
            return;
        }

        try {
            // a new file: a row left at this path by a file deleted outside of JoliMedia is replaced, never inherited
            $metadata = new MediaMetadata($this->getLibrary()->getName(), $path);
            // the security bundle is optional: without it, the uploader is unknown
            $uploadedBy = $this->tokenStorage?->getToken()?->getUser()?->getUserIdentifier();
            $metadata->recordUpload($originalName, $uploadedBy, new \DateTimeImmutable());
            $this->metadataManager->save($metadata);
        } catch (\Throwable $e) {
            $this->logger?->error('Unable to record the upload of the media "{media}".', ['media' => $path, 'exception' => $e]);
        }
    }

    /**
     * What the uploader needs to give a title to the uploaded media, when the user may do it.
     *
     * @return array{titleUrl?: string, titleToken?: string}
     */
    private function titleOffer(string $path): array
    {
        $titleEnabled = mb_strlen($path) <= MediaMetadata::PATH_MAX_LENGTH
            && $this->metadataProvider instanceof MetadataProvider
            && $this->metadataManager instanceof MetadataManager
            && \in_array(MetadataField::Title->value, $this->metadataFields, true)
            && $this->isActionGranted(AdminAction::EDIT_METADATA, new AdminAction(libraryName: $this->getLibrary()->getName(), path: $path));

        if (!$titleEnabled) {
            return [];
        }

        $token = $this->createMetadataTitleForm()->createView()->children['_token']->vars['value'] ?? null;

        return \is_string($token)
            ? ['titleUrl' => $this->mediaAdminRouter->generateUrl('metadataTitle'), 'titleToken' => $token]
            : [];
    }

    private function createMetadataTitleForm(): FormInterface
    {
        return $this->formFactory->createNamed('metadata_title', MetadataTitleType::class, null, [
            'method' => Request::METHOD_POST,
        ]);
    }

    private function createUploadForm(?string $path = null): FormInterface
    {
        $form = $this->formFactory->create(UploadType::class, null, [
            'action' => $this->mediaAdminRouter->generateUrl('upload'),
            'method' => Request::METHOD_POST,
            'config' => $this->config,
        ]);

        if (null !== $path) {
            $form->setData(['path' => $path]);
        }

        return $form;
    }

    /**
     * @return array<array{url: string, name: string}>
     */
    private function generateBreadcrumb(string $path, string $action): array
    {
        $breadcrumb = [];
        $folderName = $path;
        $breadcrumb[] = [
            'url' => $this->mediaAdminRouter->generateUrl($action),
            'name' => $this->translator->trans('media_library', domain: 'JoliMediaEasyAdminBundle'),
        ];
        $breadcrumbPaths = [];

        foreach (explode('/', $folderName) as $part) {
            if (('' === $part | '.' === $part) !== 0) {
                continue;
            }

            if ('..' === $part && [] !== $breadcrumbPaths) {
                array_pop($breadcrumbPaths);
                array_pop($breadcrumb);

                continue;
            }

            $breadcrumbPaths[] = $part;
            $currentBreadcrumbPath = implode('/', $breadcrumbPaths);
            $breadcrumb[] = [
                'url' => $this->mediaAdminRouter->generateUrl($action, ['key' => '/' . $currentBreadcrumbPath]),
                'name' => $part,
            ];
        }

        return $breadcrumb;
    }

    /**
     * Names where the blocking media is used when the usage finder is available (and knows
     * about at least one usage), else describes the first usage reported by the exception.
     */
    private function createInUseMessage(MediaInUseException $exception): string
    {
        // one more than displayed, to know whether the list is truncated
        $usages = $this->usageFinder?->find($exception->getPath(), $this->getLibrary()->getName(), self::USAGES_LIMIT + 1) ?? [];

        if ([] !== $usages) {
            $truncated = \count($usages) > self::USAGES_LIMIT;

            return $this->translator->trans(
                $truncated ? 'media.error.in_use_with_many_usages' : 'media.error.in_use_with_usages',
                [
                    '%media%' => htmlspecialchars($exception->getPath()),
                    '%count%' => $truncated ? self::USAGES_LIMIT : \count($usages),
                    // EasyAdmin renders the flash messages as raw HTML
                    '%usages%' => implode(', ', array_map(
                        static fn (MediaUsage $usage): string => htmlspecialchars($usage->label),
                        \array_slice($usages, 0, self::USAGES_LIMIT),
                    )),
                ],
                'JoliMediaEasyAdminBundle'
            );
        }

        return $this->translator->trans(
            '' === $exception->getPropertyName() ? 'media.error.in_use_by' : 'media.error.in_use',
            [
                // EasyAdmin renders the flash messages as raw HTML
                '%media%' => htmlspecialchars($exception->getPath()),
                '%field%' => htmlspecialchars($exception->getPropertyName()),
                '%entity%' => htmlspecialchars($exception->getEntityName()),
            ],
            'JoliMediaEasyAdminBundle'
        );
    }

    /**
     * Returns the key of the directory containing the given key, the root directory
     * being identified by an empty key rather than by the "." returned by dirname().
     */
    private function getParentKey(string $key): string
    {
        $parentKey = \dirname($key);

        return '.' === $parentKey ? '' : $parentKey;
    }

    private function getOriginalStorage(): OriginalStorage
    {
        return $this->getLibrary()->getOriginalStorage();
    }

    private function getLibrary(): Library
    {
        return $this->libraries->getDefault();
    }
}
