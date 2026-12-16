<?php

declare(strict_types=1);

namespace F7Media\LatchFixture\Csv;

/**
 * Maps one row of the Project Gutenberg catalogue CSV
 * (https://www.gutenberg.org/cache/epub/feeds/pg_catalog.csv, columns
 * "Text#,Type,Issued,Title,Language,Authors,Subjects,LoCC,Bookshelves")
 * to the column values expected by tx_latchfixture_book.
 */
final class CatalogueRowMapper
{
    /**
     * @param array<int, string> $row fgetcsv() row, matching the catalogue's column order
     * @return array<string, int|string>|null column values for tx_latchfixture_book, or null
     *         if the row is not usable (e.g. wrong column count)
     */
    public function map(array $row): ?array
    {
        if (count($row) < 9) {
            return null;
        }

        [$gutenbergId, $type, $issued, $title, $language, $authors, $subjects, $locc, $bookshelves] = $row;

        // The catalogue separates multiple languages with "; " (e.g. "de; en"),
        // not a plain comma.
        $languages = $this->splitList($language, ';');
        [$authorPrimary, $authorBirthYear] = $this->parsePrimaryAuthor($authors);
        [$bookshelvesWithoutCategories, $categories] = $this->splitCategories($bookshelves);
        $loccCodes = $this->splitList($locc, ';');
        $loccClass = $this->loccClass($loccCodes[0] ?? '');
        $loccPath = $this->loccPath($loccCodes[0] ?? '');

        return [
            'gutenberg_id' => (int)$gutenbergId,
            'type' => trim($type),
            'issued' => $this->parseDate($issued),
            // A handful of Gutenberg titles span multiple lines (subtitle on
            // line 2); collapse to one line so title/sortTitle stay clean.
            'title' => trim(preg_replace('/\s+/', ' ', $title) ?? $title),
            'language' => $languages[0] ?? '',
            'languages' => implode(', ', $languages),
            'authors' => trim($authors),
            'author_primary' => $authorPrimary,
            'author_birth_year' => $authorBirthYear,
            'subjects' => implode('; ', $this->splitList($subjects, ';')),
            'locc' => implode('; ', $loccCodes),
            'locc_class' => $loccClass,
            'locc_path' => $loccPath,
            'bookshelves' => implode('; ', $bookshelvesWithoutCategories),
            'categories' => implode('; ', $categories),
        ];
    }

    /**
     * @param non-empty-string $delimiter
     * @return array<int, string>
     */
    private function splitList(string $value, string $delimiter): array
    {
        $parts = array_map('trim', explode($delimiter, $value));
        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * Bookshelves mixes plain shelves with "Category: X" entries. Split the
     * "Category: " prefix into a dedicated list and strip it from the rest.
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function splitCategories(string $bookshelves): array
    {
        $shelves = [];
        $categories = [];
        foreach ($this->splitList($bookshelves, ';') as $entry) {
            if (str_starts_with($entry, 'Category: ')) {
                $categories[] = trim(substr($entry, strlen('Category: ')));
            } else {
                $shelves[] = $entry;
            }
        }
        return [$shelves, $categories];
    }

    private function parseDate(string $issued): int
    {
        $issued = trim($issued);
        if ($issued === '') {
            return 0;
        }
        $timestamp = strtotime($issued);
        return $timestamp !== false ? $timestamp : 0;
    }

    /**
     * Parses the first author of the raw Gutenberg "Authors" column, e.g.
     * "Jefferson, Thomas, 1743-1826; Adams, John, 1735-1826" into the
     * primary author's name with the trailing dates stripped, and that
     * author's birth year.
     *
     * Gracefully handles organisations without dates ("United States"),
     * unknown years ("?"), floruit notices ("active 1850"), and BC/BCE
     * years ("Plato, 428? BCE-348? BCE"), returning 0 when no birth year
     * can be determined.
     *
     * @return array{0: string, 1: int}
     */
    private function parsePrimaryAuthor(string $authors): array
    {
        $firstAuthor = trim(explode(';', $authors)[0]);
        if ($firstAuthor === '') {
            return ['', 0];
        }

        $segments = array_map('trim', explode(',', $firstAuthor));
        $lastSegment = $segments[array_key_last($segments)];

        if (!$this->looksLikeDateSegment($lastSegment)) {
            // No trailing date segment (e.g. a corporate author like "United States").
            return [$firstAuthor, 0];
        }

        $namePart = implode(', ', array_slice($segments, 0, -1));
        $birthYear = $this->parseBirthYear($lastSegment);

        return [$namePart, $birthYear];
    }

    private function looksLikeDateSegment(string $segment): bool
    {
        return (bool)preg_match('/\d|active|fl\.|\?|B\.?C\.?E?\.?/i', $segment);
    }

    /**
     * Extracts a birth year from a Gutenberg date segment such as
     * "1743-1826", "428? BCE-348? BCE", "active 1850", "?-1826" or "?".
     * Returns 0 when no usable birth year is present.
     */
    private function parseBirthYear(string $dateSegment): int
    {
        // "active 1850" / "fl. 1850" (floruit) gives no birth year.
        if (preg_match('/^(active|fl\.)/i', trim($dateSegment))) {
            return 0;
        }

        // Take the part before the first hyphen as the birth year candidate;
        // a lone value ("1826" with no range) is treated as unknown, since
        // Gutenberg uses it for the death year of an author with no known birth year.
        $parts = preg_split('/\s*-\s*/', $dateSegment, 2);
        if (!isset($parts[1])) {
            return 0;
        }
        $birthPart = $parts[0];

        if (!preg_match('/(\d{1,4})/', $birthPart, $matches)) {
            return 0;
        }

        $year = (int)$matches[1];
        $isBc = (bool)preg_match('/B\.?C\.?E?\.?/i', $birthPart);

        return $isBc ? -$year : $year;
    }

    private function loccClass(string $firstLoccCode): string
    {
        if (preg_match('/^([A-Z]+)/', $firstLoccCode, $matches)) {
            return substr($matches[1], 0, 1);
        }
        return '';
    }

    /**
     * Builds a "class/full-code" path (e.g. "E/E201") for the hierarchy
     * facet: EXT:solr's pathToHierarchy field processor turns a value like
     * "E/E201" into the Solr hierarchy tokens "0-E/" and "1-E/E201/".
     */
    private function loccPath(string $firstLoccCode): string
    {
        $class = $this->loccClass($firstLoccCode);
        if ($class === '') {
            return '';
        }
        return $firstLoccCode === $class ? $class : $class . '/' . $firstLoccCode;
    }
}
