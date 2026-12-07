<?php

namespace JoliCode\MediaBundle\Tests\Metadata\Model;

use JoliCode\MediaBundle\Metadata\Model\MediaMetadata;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class MediaMetadataTest extends TestCase
{
    public function testTextsAreTrimmedAndEmptyBecomesNull(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->setAlt('  A cat  ');
        $m->setCaption('   ');

        $this->assertSame('A cat', $m->getAlt());
        $this->assertNull($m->getCaption());
    }

    public function testTagsAreNormalized(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->setTags(['  Sport ', 'sport', 'Beach   volley', '', 'Ocean']);

        $this->assertSame(['Sport', 'Beach volley', 'Ocean'], $m->getTags());
    }

    public function testSetTagsReusesExistingTagsAndKeepsTheInputOrder(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->setTags(['a', 'b', 'c']);

        $kept = $this->tagEntities($m)[1];

        $m->setTags(['c', 'b', 'd']);

        $this->assertSame(['c', 'b', 'd'], $m->getTags());
        $this->assertSame($kept, $this->tagEntities($m)[1]);
    }

    public function testCaseOnlyTagChangeReusesTheTagEntity(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->setTags(['Sport']);

        $tag = $this->tagEntities($m)[0];

        $m->setTags(['sport']);

        $this->assertSame(['sport'], $m->getTags());
        $this->assertSame($tag, $this->tagEntities($m)[0]);
    }

    public function testIsEmpty(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $this->assertTrue($m->isEmpty());

        $m->setCopyright('© Jane');
        $this->assertFalse($m->isEmpty());

        $m->setCopyright(null);
        $m->setTags(['x']);
        $this->assertFalse($m->isEmpty());

        $m->setTags([]);
        $m->setTitle('A title');
        $this->assertFalse($m->isEmpty());
    }

    public function testTitleIsNormalized(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->setTitle('  Naïma Moutchou au CHU  ');
        $this->assertSame('Naïma Moutchou au CHU', $m->getTitle());

        $m->setTitle('   ');
        $this->assertNull($m->getTitle());
    }

    public function testRecordUploadKeepsTheEditorialFields(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->setTitle('A title');
        $m->setAlt('An alt');
        $at = new \DateTimeImmutable('2026-12-07 10:00:00');

        $m->recordUpload('WhatsApp Image 2026-12-02 at 10.32.14.jpeg', 'jane@example.com', $at);

        $this->assertSame('A title', $m->getTitle());
        $this->assertSame('An alt', $m->getAlt());
        $this->assertSame('WhatsApp Image 2026-12-02 at 10.32.14.jpeg', $m->getOriginalName());
        $this->assertSame('jane@example.com', $m->getUploadedBy());
        $this->assertEquals($at, $m->getUploadedAt());
    }

    public function testRecordUploadTruncatesTooLongValues(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->recordUpload(str_repeat('é', 300), str_repeat('u', 200), new \DateTimeImmutable());

        $this->assertSame(MediaMetadata::ORIGINAL_NAME_MAX_LENGTH, mb_strlen((string) $m->getOriginalName()));
        $this->assertSame(MediaMetadata::UPLOADED_BY_MAX_LENGTH, mb_strlen((string) $m->getUploadedBy()));
    }

    public function testRecordUploadWithoutUser(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->recordUpload('a.png', null, new \DateTimeImmutable());

        $this->assertNull($m->getUploadedBy());
        $this->assertFalse($m->isEmpty());
    }

    public function testEmptyingTheEditorialFieldsKeepsTheUploadFacts(): void
    {
        $m = new MediaMetadata('default', 'a.png');
        $m->recordUpload('IMG_4587.jpg', 'jane@example.com', new \DateTimeImmutable());
        $m->setTitle('A title');

        $m->setTitle(null);

        $this->assertFalse($m->isEmpty());
        $this->assertSame('IMG_4587.jpg', $m->getOriginalName());
    }

    public function testCopyFromCopiesEveryField(): void
    {
        $from = new MediaMetadata('default', 'a.png');
        $from->setTitle('T');
        $from->setAlt('A');
        $from->setCaption('C');
        $from->setCopyright('R');
        $from->setTags(['x']);
        $from->recordUpload('o.png', 'u', new \DateTimeImmutable('2026-12-07'));

        $to = new MediaMetadata('default', 'b.png');
        $to->copyFrom($from);

        $this->assertSame(['T', 'A', 'C', 'R', ['x'], 'o.png', 'u'], [$to->getTitle(), $to->getAlt(), $to->getCaption(), $to->getCopyright(), $to->getTags(), $to->getOriginalName(), $to->getUploadedBy()]);
        $this->assertEquals($from->getUploadedAt(), $to->getUploadedAt());
        $this->assertSame('b.png', $to->getPath());
    }

    public function testTooLongPathIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MediaMetadata('default', str_repeat('a', 256));
    }

    public function testTooLongLibraryIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MediaMetadata(str_repeat('a', 65), 'a.png');
    }

    public function testConstraints(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $m = new MediaMetadata('default', 'a.png');
        $this->assertCount(0, $validator->validate($m));

        $m->setAlt(str_repeat('a', 501));
        $this->assertCount(1, $validator->validate($m));
        $m->setAlt(null);

        $m->setTags(array_map(static fn (int $i): string => 'tag' . $i, range(1, 51)));
        $this->assertCount(1, $validator->validate($m));

        $m->setTags([str_repeat('a', 101)]);
        $this->assertCount(1, $validator->validate($m));
        $m->setTags([]);

        $m->setTitle(str_repeat('a', 256));
        $this->assertCount(1, $validator->validate($m));
    }

    /**
     * @return list<object>
     */
    private function tagEntities(MediaMetadata $metadata): array
    {
        return (new \ReflectionProperty($metadata, 'tags'))->getValue($metadata)->getValues();
    }
}
