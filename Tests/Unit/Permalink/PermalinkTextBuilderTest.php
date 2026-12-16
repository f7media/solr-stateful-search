<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Permalink;

use F7Media\SolrStatefulSearch\Permalink\PermalinkKey;
use F7Media\SolrStatefulSearch\Permalink\PermalinkTextBuilder;
use F7Media\SolrStatefulSearch\Permalink\SlugSanitizer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The text rules of a speaking permalink: composition, which facets, the cap, and that whatever
 * comes out parses back as the text of a slug.
 */
final class PermalinkTextBuilderTest extends TestCase
{
    private const array FACET_TYPES = [
        'language' => '',
        'category' => 'options',
        'decade' => 'queryGroup',
        'issued' => 'dateRange',
        'birthYear' => 'numericRange',
        'locc' => 'hierarchy',
    ];

    #[Test]
    public function termFirstThenFacetValuesInCanonicalOrder(): void
    {
        $text = $this->builder()->build(
            ['q' => 'TYPO3', 'filter' => ['language:fr', 'category:Blog', 'category:Agency'], 'sort' => 'title desc'],
            self::FACET_TYPES,
        );

        self::assertSame('typo3-agency-blog-fr', $text);
    }

    #[Test]
    public function facetValuesAloneWhenThereIsNoTerm(): void
    {
        self::assertSame('blog-fr', $this->builder()->build(['filter' => ['language:fr', 'category:Blog']], self::FACET_TYPES));
    }

    #[Test]
    public function rangeAndHierarchyFacetsAreSkippedByType(): void
    {
        $text = $this->builder()->build(
            ['filter' => ['issued:202501010000-202512312359', 'birthYear:1800-1900', 'locc:1-E/E201/', 'decade:1990s', 'language:fr']],
            self::FACET_TYPES,
        );

        self::assertSame('1990s-fr', $text);
    }

    #[Test]
    public function aFacetThePageDoesNotConfigureIsSkipped(): void
    {
        self::assertSame('fr', $this->builder()->build(['filter' => ['language:fr', 'unknown:value']], self::FACET_TYPES));
    }

    #[Test]
    public function anExplicitFacetListReplacesTheTypeRule(): void
    {
        $text = $this->builder()->build(
            ['filter' => ['language:fr', 'category:Blog', 'birthYear:1800-1900']],
            self::FACET_TYPES,
            ['birthYear', 'category'],
        );

        self::assertSame('1800-1900-blog', $text, 'facets by name: birthYear before category');
    }

    #[Test]
    public function partsAreSanitizedAndEmptyOnesDropped(): void
    {
        $text = $this->builder()->build(
            ['q' => 'Größe & Gewicht', 'filter' => ['category:Öffentlicher Sektor', 'language:???']],
            self::FACET_TYPES,
        );

        self::assertSame('groesse-gewicht-oeffentlicher-sektor', $text);
    }

    #[Test]
    public function aValueThatRepeatsTheTermAppearsOnce(): void
    {
        self::assertSame('typo3-2020', $this->builder()->build(['q' => 'TYPO3', 'filter' => ['category:TYPO3', 'decade:2020']], self::FACET_TYPES));
    }

    #[Test]
    public function nothingReadableGivesAnEmptyText(): void
    {
        self::assertSame('', $this->builder()->build([], self::FACET_TYPES));
        self::assertSame('', $this->builder()->build(['q' => '???', 'filter' => ['locc:1-E/']], self::FACET_TYPES));
    }

    #[Test]
    public function longTextIsCutOnAHyphenBeforeTheLimit(): void
    {
        $text = $this->builder()->build(
            ['q' => 'wie migriere ich eine typo3 11 installation auf typo3 13 mit composer und ddev'],
            self::FACET_TYPES,
        );

        self::assertLessThanOrEqual(PermalinkTextBuilder::MAX_LENGTH, strlen($text));
        self::assertSame('wie-migriere-ich-eine-typo3-11-installation-auf-typo3-13', $text);
    }

    #[Test]
    public function aSingleWordLongerThanTheLimitIsCutHard(): void
    {
        $text = $this->builder()->build(['q' => str_repeat('a', 100)], self::FACET_TYPES);

        self::assertSame(str_repeat('a', PermalinkTextBuilder::MAX_LENGTH), $text);
    }

    #[Test]
    public function everyTextParsesBackAsTheTextOfASlug(): void
    {
        $states = [
            ['q' => 'TYPO3', 'filter' => ['language:fr', 'category:Blog']],
            ['q' => '--leading and trailing--'],
            ['q' => 'Größe & Gewicht', 'filter' => ['category:Öffentlicher Sektor']],
            ['q' => str_repeat('word ', 30)],
            ['filter' => ['category:a/b/c']],
        ];

        foreach ($states as $state) {
            $text = $this->builder()->build($state, self::FACET_TYPES);
            $parsed = PermalinkKey::parseSlug($text . '-k3x9qa');

            self::assertNotNull($parsed, $text);
            self::assertSame($text, $parsed['text']);
            self::assertSame('k3x9qa', $parsed['key']);
        }
    }

    private function builder(): PermalinkTextBuilder
    {
        // Stand-in for the core's SlugHelper, which needs the TCA schema: the same contract
        // (lowercase, transliterated, hyphen-joined `[a-z0-9]` runs) for the characters used here.
        $sanitizer = new class extends SlugSanitizer {
            public function sanitize(string $value): string
            {
                $value = strtolower(str_replace(['ä', 'ö', 'ü', 'ß', 'Ä', 'Ö', 'Ü'], ['ae', 'oe', 'ue', 'ss', 'ae', 'oe', 'ue'], $value));

                return trim((string)preg_replace('/[^a-z0-9]+/', '-', $value), '-');
            }
        };

        return new PermalinkTextBuilder($sanitizer);
    }
}
