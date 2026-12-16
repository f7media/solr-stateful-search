<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\ViewHelpers;

use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\SearchResultSet;
use WeakMap;

/**
 * Holds the resolved search state of each result set for the duration of one render.
 *
 * Several partials ask `latch:searchState` for the state of one result set; they must get one
 * answer and one token. Keyed by the result set object itself, not by `spl_object_id()`: PHP
 * hands an id out again once the object is freed, so a second results plugin on the same page
 * could inherit the first plugin's token and state under a recycled id.
 * A WeakMap entry lives exactly as long as its result set does.
 *
 * One instance per request (a shared service), so the ViewHelper instances Fluid creates all
 * read the same map.
 *
 * @internal
 */
final class SearchStateMemo
{
    /** @var WeakMap<SearchResultSet, array<string, mixed>> */
    private WeakMap $states;

    public function __construct()
    {
        $this->states = new WeakMap();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(SearchResultSet $resultSet): ?array
    {
        return $this->states[$resultSet] ?? null;
    }

    /**
     * @param array<string, mixed> $state
     */
    public function set(SearchResultSet $resultSet, array $state): void
    {
        $this->states[$resultSet] = $state;
    }

    /**
     * Result sets that still have an entry. Freed ones do not count: their entries are gone.
     */
    public function count(): int
    {
        return count($this->states);
    }
}
