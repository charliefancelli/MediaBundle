<?php

namespace JoliCode\MediaBundle\Metadata\Search;

use function Symfony\Component\String\u;

/**
 * A search of the media library: every word of the query must be found, as a part of a word, in the path of the media
 * or in its metadata. The case, the accents and the punctuation (apostrophes, hyphens...) do not matter.
 *
 * The searchable metadata of a media are those returned by MetadataStorageInterface::listSearchable(): its title, and
 * the rest of its text.
 */
final class MediaSearchQuery
{
    /**
     * @var list<string>
     */
    private readonly array $words;

    /**
     * The words which weigh in the ranking: a one-letter word ("l" of "l'île") is in almost every title.
     *
     * @var list<string>
     */
    private readonly array $rankingWords;

    /**
     * The normalized haystacks, by path: a search normalizes each media once, for its filter and its ranking.
     *
     * @var array<string, array{all: string, title: string, text: string}>
     */
    private array $haystacks = [];

    public function __construct(string $query)
    {
        $normalized = self::normalize($query);

        $this->words = '' === $normalized ? [] : array_values(array_unique(explode(' ', $normalized)));
        $rankingWords = array_values(array_filter($this->words, static fn (string $word): bool => \strlen($word) > 1));
        $this->rankingWords = [] === $rankingWords ? $this->words : $rankingWords;
    }

    /**
     * Lowercase ASCII words separated by a single space.
     */
    public static function normalize(string $text): string
    {
        $ascii = u($text)->ascii()->lower()->toString();

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));
    }

    public function isEmpty(): bool
    {
        return [] === $this->words;
    }

    /**
     * @param array{title: ?string, text: string}|null $searchable
     */
    public function matches(string $path, ?array $searchable): bool
    {
        $haystack = $this->haystack($path, $searchable)['all'];

        foreach ($this->words as $word) {
            if (!str_contains($haystack, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The relevance of a matching media: 3 when every word is in its title, 2 when some are, 1 when some are in the
     * rest of its metadata, 0 when it is only found by its path. One-letter words do not weigh, unless the query has
     * nothing else.
     *
     * @param array{title: ?string, text: string}|null $searchable
     */
    public function score(string $path, ?array $searchable): int
    {
        $haystack = $this->haystack($path, $searchable);
        $inTitle = \count(array_filter($this->rankingWords, static fn (string $word): bool => str_contains($haystack['title'], $word)));

        if ($inTitle > 0) {
            return $inTitle === \count($this->rankingWords) ? 3 : 2;
        }

        foreach ($this->rankingWords as $word) {
            if (str_contains($haystack['text'], $word)) {
                return 1;
            }
        }

        return 0;
    }

    /**
     * @param array{title: ?string, text: string}|null $searchable
     *
     * @return array{all: string, title: string, text: string}
     */
    private function haystack(string $path, ?array $searchable): array
    {
        if (!isset($this->haystacks[$path])) {
            $title = self::normalize($searchable['title'] ?? '');
            $text = self::normalize($searchable['text'] ?? '');

            $this->haystacks[$path] = [
                'all' => self::normalize($path) . ' ' . $title . ' ' . $text,
                'title' => $title,
                'text' => $text,
            ];
        }

        return $this->haystacks[$path];
    }
}
