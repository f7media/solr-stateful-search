<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use F7Media\SolrStatefulSearch\Cache\CacheIdentifier;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Min/max for a numeric Solr field, via Solr's stats component, scoped like the search.
 *
 * Range facets cannot express their own bounds: `getUriValue()` on a range facet item yields
 * the configured start/end placeholders (typically "0-0"), and the real bounds are a property
 * of the *index*, not of the result set. So they need a separate stats query, which the
 * server-side render reaches through {@see \F7Media\SolrStatefulSearch\ViewHelpers\FieldStatsViewHelper}.
 *
 * The query is built by {@see ScopedQueryFactory}: without the site hash, access groups and the
 * plugin's filters, the bounds would be the whole core's — a slider offering another site's years,
 * or revealing values that exist only in restricted documents.
 *
 * The bounds do not depend on the visitor's filters, only on the scope and the index, so they are
 * cached across requests in the suggest cache ({@see SolrCacheKey}: core, query, field) for
 * {@see CacheIdentifier::BOUNDS_LIFETIME}. Without that, every uncached render of a page with a
 * numeric range facet would cost one Solr query more than vanilla EXT:solr. The lifetime is short
 * because bounds that grow after a reindex close an open range at the stale maximum until the
 * entry expires. Missing bounds and Solr errors are not cached: a render during indexing must not
 * pin the widget at 0–0.
 *
 * Also memoised per plugin and field for one render. Registered `shared: false`, so the memo
 * cannot outlive the request in a long-running runtime.
 *
 * @phpstan-type FieldBounds array{min: float, max: float}
 *
 * @internal
 */
final class FieldStatsService
{
    /**
     * @var array<string, FieldBounds>
     */
    private array $memo = [];

    public function __construct(
        private readonly SearchScopeFactory $scopeFactory,
        private readonly ScopedQueryFactory $queryFactory,
        private readonly CacheManager $cacheManager,
    ) {
    }

    /**
     * Returns zeroes rather than throwing on any failure: a missing range bound degrades the
     * widget to a neutral state, while an exception would take the whole results page down.
     *
     * @return FieldBounds
     */
    public function forField(ServerRequestInterface $request, int $pluginId, string $field): array
    {
        if ($field === '') {
            return $this->empty();
        }

        return $this->memo[$pluginId . '/' . $field] ??= $this->query($request, $pluginId, $field);
    }

    /**
     * @return FieldBounds
     */
    private function query(ServerRequestInterface $request, int $pluginId, string $field): array
    {
        $scope = $this->scopeFactory->forRequest($request, $pluginId);

        if ($scope === null) {
            return $this->empty();
        }

        $query = $this->queryFactory->stats($scope->configuration, $scope->pageId, $scope->frontendUserGroupIds, $field);
        $cache = $this->cache();
        $entryId = SolrCacheKey::for($query, $scope->connection, 'b', $field);
        $cached = $cache?->get($entryId);

        if (is_array($cached) && is_float($cached['min'] ?? null) && is_float($cached['max'] ?? null)) {
            return ['min' => $cached['min'], 'max' => $cached['max']];
        }

        try {
            $decoded = json_decode((string)$scope->connection->getReadService()->search($query)->getRawResponse(), true);
        } catch (\Throwable) {
            return $this->empty();
        }

        $stats = FieldStats::fromResponse($decoded, $field);

        if ($stats === null) {
            return $this->empty();
        }

        $bounds = ['min' => $stats->min, 'max' => $stats->max];
        $cache?->set($entryId, $bounds, [], CacheIdentifier::BOUNDS_LIFETIME);

        return $bounds;
    }

    private function cache(): ?FrontendInterface
    {
        try {
            return $this->cacheManager->getCache(CacheIdentifier::SUGGEST);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return FieldBounds
     */
    private function empty(): array
    {
        return ['min' => 0.0, 'max' => 0.0];
    }
}
