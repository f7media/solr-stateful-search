<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Permalink;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use F7Media\SolrStatefulSearch\Exception\PermalinkStateException;
use F7Media\SolrStatefulSearch\Exception\PermalinkTooLargeException;
use F7Media\SolrStatefulSearch\Search\FreeTextVocabulary;
use F7Media\SolrStatefulSearch\State\FilterGrammar;
use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use Psr\Clock\ClockInterface;

/**
 * Turns a search state into a permalink: the same state always yields the same key.
 *
 * What is stored is the shareable part of a search — query, filters, sorting — in canonical form
 * ({@see SearchStateCanonicalizer}), bound to the routed site, page and language and to the
 * verified plugin. Page number and results per page are left out: a shared search starts at its
 * first page, in the recipient's page size.
 *
 * ## One row per state, under concurrency
 *
 * `state_hash` is UNIQUE. The minter looks the state up first and inserts only when it is new;
 * two visitors minting the same state at the same moment both miss the lookup, one insert wins,
 * the other hits the constraint and re-reads the winner's row. A key collision (two states whose
 * hashes share a prefix) hits the other UNIQUE key and the key is extended.
 *
 * ## Bounded rows
 *
 * A script can mint as many distinct states as it likes; every one is a row. Their number is
 * bounded by admission control (the admission event fires for the `permalink` action) and by the
 * garbage collection; the size of each one is bounded here: a query as long as the free-text
 * guard accepts, at most {@see MAX_FILTERS} filters of at most {@see MAX_FILTER_LENGTH}
 * characters, a sort string of at most {@see MAX_SORT_LENGTH}.
 *
 * ## Keys
 *
 * Derived from the state hash, extended on a collision: {@see PermalinkKey}.
 *
 * The readable text in front of the key is not the minter's business: {@see PermalinkTextBuilder}.
 *
 * @phpstan-import-type StoredState from Permalink
 *
 * @internal
 */
final class PermalinkMinter
{
    public const int MAX_FILTERS = 50;

    public const int MAX_FILTER_LENGTH = 200;

    public const int MAX_SORT_LENGTH = 100;

    public function __construct(
        private readonly PermalinkRepository $repository,
        private readonly SearchStateCanonicalizer $canonicalizer,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param array<array-key, mixed> $searchArguments The posted `tx_solr` arguments.
     * @param list<string> $sortingOptions Option names the plugin configures
     *        (`plugin.tx_solr.search.sorting.options`); a sort naming any other option is dropped.
     * @throws PermalinkTooLargeException
     */
    public function mint(string $siteIdentifier, int $pageId, int $languageId, int $pluginId, array $searchArguments, array $sortingOptions = []): Permalink
    {
        $arguments = $this->shareable($searchArguments, $sortingOptions);
        $this->assertBounded($arguments);
        $hash = hash('sha256', $siteIdentifier . "\n" . $this->canonicalizer->canonicalize($arguments, $pageId, $languageId, $pluginId));

        $existing = $this->repository->findByStateHash($hash);
        if ($existing !== null) {
            return $existing;
        }

        foreach (PermalinkKey::LENGTHS as $length) {
            $key = PermalinkKey::derive($hash, $length);
            try {
                $this->repository->insert($key, $hash, $arguments, $siteIdentifier, $pageId, $languageId, $pluginId, $this->clock->now()->getTimestamp());
            } catch (UniqueConstraintViolationException) {
                // Either the state was minted concurrently (return that row) or the key is taken
                // by another state (extend it).
                $concurrent = $this->repository->findByStateHash($hash);
                if ($concurrent !== null) {
                    return $concurrent;
                }
                continue;
            }

            $minted = $this->repository->findByKey($key);
            if ($minted !== null) {
                return $minted;
            }
        }

        throw new PermalinkStateException('Could not mint a unique permalink key', 1790238500);
    }

    /**
     * The shareable part in the stored shape: `q` and `sort` as non-empty strings, `filter` as the
     * canonical flat list (grouped, de-duplicated, sorted; entries EXT:solr would ignore dropped).
     *
     * A sort is kept only when it has EXT:solr's format and names configured options: EXT:solr
     * throws on an unknown option name, and a permalink storing one would answer with an error on
     * every visit. Dropped, not refused — the shared state is still worth sharing without it.
     *
     * @param array<array-key, mixed> $searchArguments
     * @param list<string> $sortingOptions
     * @return StoredState
     */
    private function shareable(array $searchArguments, array $sortingOptions): array
    {
        $arguments = [];

        if (is_string($searchArguments['q'] ?? null) && $searchArguments['q'] !== '') {
            $arguments['q'] = $searchArguments['q'];
        }

        $filters = FilterGrammar::flatten(FilterGrammar::group(is_array($searchArguments['filter'] ?? null) ? $searchArguments['filter'] : []));
        if ($filters !== []) {
            $arguments['filter'] = $filters;
        }

        $sort = $searchArguments['sort'] ?? null;
        if (is_string($sort) && $this->isConfiguredSort($sort, $sortingOptions)) {
            $arguments['sort'] = $sort;
        }

        return $arguments;
    }

    /**
     * EXT:solr's own format check (SortingComponent), then every option name must be configured.
     *
     * @param list<string> $sortingOptions
     */
    private function isConfiguredSort(string $sort, array $sortingOptions): bool
    {
        if (preg_match('/^([a-z0-9_]+ (asc|desc)[, ]*)*([a-z0-9_]+ (asc|desc))+$/i', $sort) !== 1) {
            return false;
        }

        foreach (array_map('trim', explode(',', $sort)) as $part) {
            if (!in_array(explode(' ', $part)[0], $sortingOptions, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param StoredState $arguments
     */
    private function assertBounded(array $arguments): void
    {
        $filters = $arguments['filter'] ?? [];

        if (mb_strlen($arguments['q'] ?? '') > FreeTextVocabulary::MAX_TERM_LENGTH
            || mb_strlen($arguments['sort'] ?? '') > self::MAX_SORT_LENGTH
            || count($filters) > self::MAX_FILTERS
            || array_filter($filters, static fn (string $filter): bool => mb_strlen($filter) > self::MAX_FILTER_LENGTH) !== []
        ) {
            throw new PermalinkTooLargeException('Search state too large for a permalink', 1790238501);
        }
    }
}
