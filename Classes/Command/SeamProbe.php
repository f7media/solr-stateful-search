<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Command;

use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\Facets\AbstractFacet;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\Facets\AbstractFacetItem;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\Facets\RangeBased\DateRange\DateRangeFacet;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\Facets\RangeBased\NumericRange\NumericRangeFacet;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\SearchResultSet;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\SearchResultSetService;
use ApacheSolrForTypo3\Solr\Domain\Search\SearchRequest;
use ApacheSolrForTypo3\Solr\Search;
use ApacheSolrForTypo3\Solr\System\Configuration\TypoScriptConfiguration;
use ApacheSolrForTypo3\Solr\System\Solr\SolrConnection;
use F7Media\SolrStatefulSearch\Search\FieldStats;
use F7Media\SolrStatefulSearch\Search\ScopedQueryFactory;
use F7Media\SolrStatefulSearch\State\FilterGrammar;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Runs searches for one plugin scope, in-process, and probes whether a facet's values round-trip
 * as filters ({@see SeamGateCommand}).
 *
 * @internal
 */
final readonly class SeamProbe
{
    public function __construct(
        private TypoScriptConfiguration $configuration,
        private SolrConnection $connection,
        private ScopedQueryFactory $queryFactory,
        private int $pageId,
        private int $languageId,
    ) {
    }

    /**
     * EXT:solr's initial search for the scope: no query, no filter.
     */
    public function baseline(): SearchResultSet
    {
        return $this->search([]);
    }

    public function probe(AbstractFacet $facet, int $baselineTotal): ProbeResult
    {
        return match (true) {
            $facet instanceof NumericRangeFacet => $this->probeRange($facet, $baselineTotal),
            // Its filter value is a pair of formatted dates, not integers; the no-JS form composes
            // it (RangeArgumentNormalizerMiddleware), and the functional rendering tests cover it.
            $facet instanceof DateRangeFacet => ProbeResult::skipped('date range, covered by the rendering tests'),
            default => $this->probeOption($facet, $baselineTotal),
        };
    }

    /**
     * Posts the item whose count proves most: neither zero nor the whole result set, so a pass
     * cannot be a filter that was ignored. The total must equal the item's count.
     */
    private function probeOption(AbstractFacet $facet, int $baselineTotal): ProbeResult
    {
        $candidate = null;
        foreach ($facet->getAllFacetItems() as $item) {
            if ($item instanceof AbstractFacetItem && $item->getDocumentCount() > 0 && $item->getDocumentCount() < $baselineTotal) {
                $candidate = $item;
                break;
            }
        }

        if ($candidate === null) {
            return ProbeResult::skipped('no item narrower than the baseline');
        }

        $value = (string)$candidate->getUriValue();
        $expected = $candidate->getDocumentCount();
        $actual = $this->search([$facet->getName() => [$value]])->getAllResultCount();

        return ProbeResult::judged($actual === $expected, mb_strimwidth($value, 0, 32, '…'), sprintf('%d (item count %d)', $actual, $expected));
    }

    /**
     * A range facet has no postable item value (its configured start/end are placeholders), so the
     * index bounds come from a scoped stats query and the span is split in two. The halves must sum
     * to the documents carrying the field — documents without it are outside every range — which
     * an ignored filter cannot do: it returns the baseline twice.
     */
    private function probeRange(NumericRangeFacet $facet, int $baselineTotal): ProbeResult
    {
        $stats = $this->fieldStats($facet->getField());
        $min = $stats === null ? 0 : (int)floor($stats->min);
        $max = $stats === null ? 0 : (int)ceil($stats->max);

        if ($stats === null || $max <= $min) {
            return ProbeResult::skipped('no numeric bounds; a date range needs its own probe');
        }

        $mid = $min + intdiv($max - $min, 2);
        $lower = $this->search([$facet->getName() => [$min . '-' . $mid]])->getAllResultCount();
        $upper = $this->search([$facet->getName() => [($mid + 1) . '-' . $max]])->getAllResultCount();

        return ProbeResult::judged(
            $lower + $upper === $stats->count && !($lower === $baselineTotal && $upper === $baselineTotal),
            sprintf('%d-%d | %d-%d', $min, $mid, $mid + 1, $max),
            sprintf('%d + %d = %d (documents with the field %d)', $lower, $upper, $lower + $upper, $stats->count),
        );
    }

    private function fieldStats(string $field): ?FieldStats
    {
        $query = $this->queryFactory->stats($this->configuration, $this->pageId, [0, -1], $field);

        try {
            $decoded = json_decode((string)$this->connection->getReadService()->search($query)->getRawResponse(), true);
        } catch (\Throwable) {
            return null;
        }

        return FieldStats::fromResponse($decoded, $field);
    }

    /**
     * @param array<string, list<string>> $filters Facet name → values.
     */
    private function search(array $filters): SearchResultSet
    {
        // No `q`: an absent query is EXT:solr's initial search, which the plugin's FlexForm can
        // enable; an empty string would be a different, usually empty, search.
        $arguments = $filters === [] ? [] : ['filter' => FilterGrammar::flatten($filters)];

        // Vendor prototypes with runtime constructor arguments, which DI cannot provide.
        $searchRequest = GeneralUtility::makeInstance(
            SearchRequest::class,
            [SearchRequest::DEFAULT_PLUGIN_NAMESPACE => $arguments],
            $this->pageId,
            $this->languageId,
            $this->configuration,
        );

        // The vendor controller sets this through its SearchRequestBuilder. Left at 0, EXT:solr
        // treats the search as "results hidden" and reports numFound as 0.
        $searchRequest->setResultsPerPage($this->configuration->getSearchResultsPerPage());

        $service = GeneralUtility::makeInstance(
            SearchResultSetService::class,
            $this->configuration,
            GeneralUtility::makeInstance(Search::class, $this->connection),
        );

        return $service->search($searchRequest);
    }
}
