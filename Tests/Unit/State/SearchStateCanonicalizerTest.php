<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\State;

use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rule under test, in both directions: two states share a canonical form exactly when
 * EXT:solr renders them identically (plan §3.2 H8).
 */
final class SearchStateCanonicalizerTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function equivalentStates(): array
    {
        return [
            'filter order' => [['filter' => ['a:1', 'b:2']], ['filter' => ['b:2', 'a:1']]],
            'value order within a facet' => [['filter' => ['a:2', 'a:1']], ['filter' => ['a:1', 'a:2']]],
            'duplicate filter' => [['filter' => ['a:1', 'a:1']], ['filter' => ['a:1']]],
            'filter without a colon is ignored by EXT:solr' => [['filter' => ['a:1', 'junk']], ['filter' => ['a:1']]],
            'filter with an empty name is ignored' => [['filter' => ['a:1', ':x']], ['filter' => ['a:1']]],
            'numeric page with leading zero' => [['page' => '02'], ['page' => '2']],
            'page as int or string' => [['page' => 2], ['page' => '2']],
            'resultsPerPage as int or string' => [['resultsPerPage' => 25], ['resultsPerPage' => '25']],
            'argument order' => [['q' => 'x', 'filter' => ['a:1']], ['filter' => ['a:1'], 'q' => 'x']],
            'keys a search form never posts' => [['filter' => ['a:1'], 'junk' => 'random'], ['filter' => ['a:1']]],
        ];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    #[Test]
    #[DataProvider('equivalentStates')]
    public function equivalentStatesShareOneCanonicalForm(array $a, array $b): void
    {
        $subject = new SearchStateCanonicalizer();

        self::assertSame($subject->canonicalize($a, 1, 0, 1), $subject->canonicalize($b, 1, 0, 1));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function distinctStates(): array
    {
        return [
            // Absent q is EXT:solr's initial search, '' an (often empty) empty-query search.
            'absent q versus empty q' => [[], ['q' => '']],
            // EXT:solr records the used page as given; pagination renders 0 and 1 differently.
            'absent page versus page 1' => [[], ['page' => '1']],
            'different filter value' => [['filter' => ['a:1']], ['filter' => ['a:2']]],
            // Only the first colon separates name and value.
            'colon inside the value' => [['filter' => ['a:b:c']], ['filter' => ['a:b']]],
            'different sort' => [['sort' => 'title asc'], ['sort' => 'title desc']],
            'q case is significant' => [['q' => 'Rome'], ['q' => 'rome']],
            // An array where a scalar belongs must not collide with a well-formed state.
            'array page versus scalar page' => [['page' => ['1']], ['page' => '1']],
        ];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    #[Test]
    #[DataProvider('distinctStates')]
    public function distinctStatesKeepDistinctForms(array $a, array $b): void
    {
        $subject = new SearchStateCanonicalizer();

        self::assertNotSame($subject->canonicalize($a, 1, 0, 1), $subject->canonicalize($b, 1, 0, 1));
    }

    #[Test]
    public function pageLanguageAndPluginAreKeyed(): void
    {
        $subject = new SearchStateCanonicalizer();
        $state = ['filter' => ['a:1']];

        $forms = [
            $subject->canonicalize($state, 1, 0, 1),
            $subject->canonicalize($state, 2, 0, 1),
            $subject->canonicalize($state, 1, 1, 1),
            $subject->canonicalize($state, 1, 0, 2),
        ];

        self::assertCount(4, array_unique($forms));
    }

    #[Test]
    public function foreignArgumentsAreDetected(): void
    {
        $subject = new SearchStateCanonicalizer();

        self::assertFalse($subject->hasForeignArguments(['q' => 'x', 'filter' => [], 'page' => '1', 'sort' => 's', 'resultsPerPage' => '10']));
        self::assertTrue($subject->hasForeignArguments(['grouping' => ['a']]));
        self::assertTrue($subject->hasForeignArguments(['q' => 'x', 'junk' => 'y']));
        self::assertTrue($subject->hasForeignArguments([0 => 'numeric key']));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: list<string>}>
     */
    public static function shapes(): array
    {
        return [
            'well-formed' => [['q' => 'x', 'filter' => ['a:1'], 'page' => '1', 'sort' => 's', 'resultsPerPage' => 10], ['q' => 'x', 'filter' => ['a:1'], 'page' => '1', 'sort' => 's', 'resultsPerPage' => 10], []],
            'q as array' => [['q' => ['x']], [], ['q']],
            'sort as array' => [['sort' => ['title asc']], [], ['sort']],
            'page as array' => [['page' => ['2']], [], ['page']],
            'filter as scalar' => [['filter' => 'a:1'], [], ['filter']],
            'nested filter entry dropped alone' => [['filter' => ['a:1', ['b:2'], 'c:3']], ['filter' => ['a:1', 'c:3']], ['filter']],
            'filter with string keys is reindexed only when touched' => [['filter' => ['x' => 'a:1']], ['filter' => ['x' => 'a:1']], []],
            'unknown keys are not a question of shape' => [['grouping' => ['on'], 'junk' => ['x']], ['grouping' => ['on'], 'junk' => ['x']], []],
        ];
    }

    /**
     * EXT:solr's controller throws a TypeError on these shapes.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $expected
     * @param list<string> $dropped
     */
    #[Test]
    #[DataProvider('shapes')]
    public function sanitizeDropsWhatTheVendorControllerCannotTake(array $arguments, array $expected, array $dropped): void
    {
        $subject = new SearchStateCanonicalizer();

        self::assertSame([$expected, $dropped], $subject->sanitize($arguments));
        self::assertSame($dropped === [], $subject->isWellFormed($arguments));
    }
}
