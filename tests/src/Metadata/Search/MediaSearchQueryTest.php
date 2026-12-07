<?php

namespace JoliCode\MediaBundle\Tests\Metadata\Search;

use JoliCode\MediaBundle\Metadata\Search\MediaSearchQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MediaSearchQueryTest extends TestCase
{
    private const PATH = 'actu/WhatsApp Image 2026-12-02 at 10.32.14.jpeg';

    private const SEARCHABLE = [
        'title' => 'Naïma Moutchou lors de sa visite au CHU de Guadeloupe',
        'text' => 'Déplacement ministériel au CHU Jean Dupont / RCI Les Abymes',
    ];

    #[DataProvider('provideMatchingQueries')]
    public function testMatches(string $query): void
    {
        $this->assertTrue((new MediaSearchQuery($query))->matches(self::PATH, self::SEARCHABLE));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideMatchingQueries(): iterable
    {
        yield 'one word of the title' => ['Moutchou'];
        yield 'two words, lowercase, no accent' => ['naima moutchou'];
        yield 'an acronym' => ['CHU'];
        yield 'two words in another order' => ['guadeloupe chu'];
        yield 'title and other metadata' => ['Moutchou Abymes'];
        yield 'the credit' => ['Jean Dupont'];
        yield 'the file name' => ['whatsapp'];
        yield 'a part of a word' => ['moutch'];
        yield 'extra spaces' => ['  Moutchou   CHU  '];
    }

    public function testEveryWordMustBeFound(): void
    {
        $this->assertFalse((new MediaSearchQuery('Moutchou Martinique'))->matches(self::PATH, self::SEARCHABLE));
    }

    public function testAMediaWithoutMetadataIsMatchedByItsPath(): void
    {
        $this->assertTrue((new MediaSearchQuery('whatsapp 2026'))->matches(self::PATH, null));
        $this->assertFalse((new MediaSearchQuery('moutchou'))->matches(self::PATH, null));
    }

    public function testApostrophesHyphensAndAccentsDoNotMatter(): void
    {
        $searchable = ['title' => 'L’Hôpital de Pointe-à-Pitre', 'text' => ''];

        $this->assertTrue((new MediaSearchQuery("l'hopital"))->matches('a.jpg', $searchable));
        $this->assertTrue((new MediaSearchQuery('pointe a pitre'))->matches('a.jpg', $searchable));
        $this->assertTrue((new MediaSearchQuery('POINTE-À-PITRE'))->matches('a.jpg', $searchable));
    }

    public function testNormalize(): void
    {
        $this->assertSame('l hopital de pointe a pitre', MediaSearchQuery::normalize('  L’Hôpital de Pointe-à-Pitre '));
        $this->assertSame('naima', MediaSearchQuery::normalize('NAÏMA'));
    }

    public function testAnEmptyQuery(): void
    {
        $this->assertTrue((new MediaSearchQuery(" - ' "))->isEmpty());
        $this->assertFalse((new MediaSearchQuery('a'))->isEmpty());
    }

    public function testOneLetterWordsDoNotWeighInTheRanking(): void
    {
        $query = new MediaSearchQuery("l'ile Moutchou");

        // "l" is in almost every title: it must not lift a media whose title only shares it
        $this->assertSame(1, $query->score('a.jpg', ['title' => 'Le palais', 'text' => 'Moutchou']));
        $this->assertSame(3, $query->score('b.jpg', ['title' => 'Moutchou sur l’île', 'text' => '']));
    }

    public function testTheHaystackOfAPathIsNormalizedOnce(): void
    {
        $query = new MediaSearchQuery('moutchou');
        $searchable = ['title' => 'Moutchou', 'text' => ''];

        $this->assertTrue($query->matches('a.jpg', $searchable));
        // the normalized haystack of a path is memoized: a second, different, lookup for the same path reuses it
        $this->assertTrue($query->matches('a.jpg', ['title' => 'Other', 'text' => '']));
        $this->assertSame(3, $query->score('a.jpg', ['title' => 'Other', 'text' => '']));
    }

    public function testTheTitleWeighsTheMost(): void
    {
        $query = new MediaSearchQuery('moutchou chu');

        $this->assertSame(3, $query->score('a.jpg', ['title' => 'Moutchou au CHU', 'text' => '']));
        $this->assertSame(2, $query->score('b.jpg', ['title' => 'Moutchou', 'text' => 'CHU']));
        $this->assertSame(1, $query->score('c.jpg', ['title' => null, 'text' => 'Moutchou CHU']));
        $this->assertSame(0, $query->score('moutchou/chu.jpg', null));
    }
}
