<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use ApacheSolrForTypo3\Solr\Domain\Search\Query\Query;
use ApacheSolrForTypo3\Solr\Domain\Search\Query\QueryBuilder;
use ApacheSolrForTypo3\Solr\Domain\Search\Query\SuggestQuery;
use ApacheSolrForTypo3\Solr\System\Configuration\TypoScriptConfiguration;
use Solarium\Component\ComponentAwareQueryInterface;
use Solarium\Component\Stats\Stats;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Builds the Solr queries this extension sends on its own — suggest and field stats — with the
 * same scope the vendor search applies to its results.
 *
 * ## Why this exists
 *
 * EXT:solr's search does not scope itself in `QueryBuilder::buildSearchQuery()`. Site and access
 * scoping arrive later, from `AccessComponent`, a listener on `AfterSearchQueryHasBeenPreparedEvent`
 * that adds the `siteHash` filter (from `plugin.tx_solr.search.query.allowedSites`) and the
 * `{!typo3access}` filter (from the visitor's frontend groups). A query built outside that
 * pipeline — a bare `*:*` with `facet.prefix` or a stats component — carries neither, and also
 * misses the TypoScript and FlexForm filters. It then answers from every site on the core and
 * from documents the visitor may not read: the vocabulary of restricted documents leaks through
 * autocomplete, and their values through range bounds.
 *
 * Every query built here therefore gets the three scopes from EXT:solr's own `QueryBuilder`, so
 * the scoping logic stays the vendor's and follows it across releases:
 *
 *  - `useFiltersFromTypoScript()` — `plugin.tx_solr.search.query.filter`, including whatever a
 *    plugin's FlexForm overlaid onto the configuration ({@see PluginConfigurationFactory}),
 *  - `useSiteHashFromTypoScript($pageId)` — the sites `allowedSites` admits for this page,
 *  - `useUserAccessGroups($groups)` — public documents plus the visitor's groups.
 *
 * For suggest this is exactly `QueryBuilder::buildSuggestQuery()`, which EXT:solr's own
 * SuggestService uses; for stats the same three calls are applied to a rows=0 query.
 *
 * @internal
 */
final readonly class ScopedQueryFactory
{
    /**
     * A facet.prefix query over the suggest field, scoped like the search.
     *
     * EXT:solr's SuggestQuery splits multi-word input: the words before the last become the main
     * query, the last word the prefix, so "french hist" suggests `hist…` terms among documents
     * matching "french". {@see suggestPrefix()} returns the part that was used as prefix.
     *
     * @param list<int> $frontendUserGroupIds The visitor's groups; public documents are always included.
     * @param bool $indexOrder Sort terms alphabetically instead of by frequency — what an exact
     *                         membership test needs: with `facet.limit = 1` the first term at or
     *                         after the prefix is the term itself, if it is indexed at all.
     */
    public function suggest(
        TypoScriptConfiguration $configuration,
        int $pageId,
        array $frontendUserGroupIds,
        string $keywords,
        int $limit,
        bool $indexOrder = false,
    ): SuggestQuery {
        $query = $this->queryBuilder($configuration)->buildSuggestQuery($keywords, [], $pageId, $frontendUserGroupIds);

        // SuggestQuery reads field and limit from `plugin.tx_solr.suggest`; set both explicitly so
        // a missing suggestField cannot produce a facet query over no field, and the caller
        // controls its own response size.
        $query->addParam('facet.field', $this->suggestField($configuration));
        $query->addParam('facet.limit', (string)$limit);
        if ($indexOrder) {
            $query->addParam('facet.sort', 'index');
        }
        $query->setRows(0);

        return $query;
    }

    public function suggestField(TypoScriptConfiguration $configuration): string
    {
        $field = $configuration->getValueByPathOrDefaultValue('plugin.tx_solr.suggest.suggestField', 'spell');

        return is_string($field) && $field !== '' ? $field : 'spell';
    }

    /**
     * The words SuggestQuery puts before the prefix, and the prefix itself — mirroring its split,
     * including `plugin.tx_solr.suggest.treatMultipleTermsAsSingleTerm`.
     *
     * @return array{0: string, 1: string}
     */
    public function splitKeywords(TypoScriptConfiguration $configuration, string $keywords): array
    {
        if ($configuration->getValueByPathOrDefaultValue('plugin.tx_solr.suggest.treatMultipleTermsAsSingleTerm', false)) {
            return ['', $keywords];
        }

        preg_match('/^(:?(.* |))([^ ]+)$/', $keywords, $matches);

        return [trim($matches[2] ?? ''), trim($matches[3] ?? '')];
    }

    /**
     * A rows=0 query carrying a stats component for $field, scoped like the search.
     *
     * @param list<int> $frontendUserGroupIds
     */
    public function stats(
        TypoScriptConfiguration $configuration,
        int $pageId,
        array $frontendUserGroupIds,
        string $field,
    ): Query {
        // Not chained: the abstract builder's fluent methods return AbstractQueryBuilder, which
        // does not declare the site-hash and access methods.
        $builder = $this->queryBuilder($configuration);
        $builder->newSearchQuery('');
        $builder->useQueryString('*:*');
        $builder->useFiltersFromTypoScript();
        $builder->useSiteHashFromTypoScript($pageId);
        $builder->useUserAccessGroups($frontendUserGroupIds);
        $builder->useOmitHeader();
        $query = $builder->getQuery();

        $query->setRows(0);

        $stats = $query->getComponent(ComponentAwareQueryInterface::COMPONENT_STATS, true);
        if ($stats instanceof Stats) {
            $stats->createField($field);
        }

        return $query;
    }

    private function queryBuilder(TypoScriptConfiguration $configuration): QueryBuilder
    {
        return GeneralUtility::makeInstance(QueryBuilder::class, $configuration);
    }
}
