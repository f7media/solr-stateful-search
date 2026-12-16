<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\State;

use F7Media\SolrStatefulSearch\State\FilterGrammar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FilterGrammarTest extends TestCase
{
    #[Test]
    public function groupThenFlattenRoundTripsACanonicalList(): void
    {
        $flat = ['author:Twain, Mark', 'language:en', 'language:fr', 'subject:History: Rome'];

        self::assertSame($flat, FilterGrammar::flatten(FilterGrammar::group($flat)));
    }

    #[Test]
    public function groupSplitsOnTheFirstColonOnly(): void
    {
        self::assertSame(['subject' => ['History: Rome']], FilterGrammar::group(['subject:History: Rome']));
    }

    #[Test]
    public function groupSortsDeduplicatesAndDropsWhatEXTSolrIgnores(): void
    {
        $grouped = FilterGrammar::group(['b:2', 'a:1', 'b:1', 'b:2', 'junk', ':empty-name', 42, ['nested']]);

        self::assertSame(['a' => ['1'], 'b' => ['1', '2']], $grouped);
    }

    #[Test]
    public function flattenKeepsValueOrderPerFacet(): void
    {
        self::assertSame(['a:2', 'a:1', 'b:x'], FilterGrammar::flatten(['a' => ['2', '1'], 'b' => ['x']]));
    }
}
