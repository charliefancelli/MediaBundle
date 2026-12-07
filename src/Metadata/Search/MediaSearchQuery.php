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

    public function __construct(string $query)
    {
        $normalized = self::normalize($query);

        $this->words = '' === $normalized ? [] : array_values(array_unique(explode(' ', $normalized)));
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
        $haystack = self::normalize($path . ' ' . ($searchable['title'] ?? '') . ' ' . ($searchable['text'] ?? ''));

        foreach ($this->words as $word) {
            if (!str_contains($haystack, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The relevance of a matching media: 3 when every word is in its title, 2 when some are, 1 when some are in the
     * rest of its metadata, 0 when it is only found by its path.
     *
     * @param array{title: ?string, text: string}|null $searchable
     */
    public function score(string $path, ?array $searchable): int
    {
        $title = self::normalize($searchable['title'] ?? '');
        $inTitle = \count(array_filter($this->words, static fn (string $word): bool => str_contains($title, $word)));

        if ($inTitle > 0) {
            return $inTitle === \count($this->words) ? 3 : 2;
        }

        $text = self::normalize($searchable['text'] ?? '');

        foreach ($this->words as $word) {
            if (str_contains($text, $word)) {
                return 1;
            }
        }

        return 0;
    }
}
