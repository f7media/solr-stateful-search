<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\ViewHelpers;

use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\Facets\AbstractFacet;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\Facets\AbstractFacetItem;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\SearchResultSet;
use ApacheSolrForTypo3\Solr\Domain\Search\SearchRequest;
use F7Media\SolrStatefulSearch\Configuration\SearchSettings;
use F7Media\SolrStatefulSearch\Exception\PluginNamespaceException;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\Middleware\FreeTextGuardMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Resolves everything the stateful-search partials need in one call.
 *
 * Usage:
 *
 *   <f:variable name="state" value="{latch:searchState(resultSet: resultSet)}"/>
 *
 * Returns:
 *
 *   pluginId      int     default-language tt_content uid of this plugin instance
 *   pageId        int
 *   languageId    int
 *   q             string  the current query, '' when none
 *   sort          string  carried so a facet click keeps the sorting
 *   permalinks    bool    whether "link to this search" is enabled (settings.permalinks.enable)
 *   droppedQ      string  a term the free-text guard dropped from this request, '' otherwise
 *   keepFilters   bool    EXT:solr's search.keepExistingParametersForNewSearches: a new query keeps the filters
 *   activeFilters list<ActiveFilter>
 *
 * `activeFilters` carries the *flat* `facetName:value` form EXT:solr's own filter arguments
 * use, because that is what the no-JS fallback posts back as `tx_solr[filter][]`. Each entry
 * also keeps its facet name separately so a facet's own form can exclude its own values from
 * the hidden inputs — a facet form must carry every *other* facet's state, but express its own
 * as checkboxes.
 *
 * Results-per-page is deliberately not carried: EXT:solr keeps a chosen value in the visitor's
 * session and applies it to every later search, and posting it with every form would give every
 * visitor a session cookie on their first click — which also makes that response uncacheable.
 *
 * @phpstan-type ActiveFilter array{facet: string, facetLabel: string, value: string, flat: string, label: string}
 * @phpstan-type FormState array{pluginId: int, pageId: int, languageId: int, q: string, sort: string, permalinks: bool, droppedQ: string, keepFilters: bool, activeFilters: list<ActiveFilter>}
 *
 * Several partials call this for one render; the result is memoised per result set
 * ({@see SearchStateMemo}, keyed by the object itself).
 */
final class SearchStateViewHelper extends AbstractViewHelper
{
    use RequestAwareTrait;

    /**
     * Returns an array, so Fluid must not run it through htmlspecialchars.
     */
    protected $escapeOutput = false;

    public function __construct(
        private readonly SearchStateMemo $memo,
    ) {
    }

    public function initializeArguments(): void
    {
        $this->registerArgument('resultSet', SearchResultSet::class, 'The current result set', true);
    }

    /**
     * @return FormState
     */
    #[\Override]
    public function render(): array
    {
        $resultSet = $this->arguments['resultSet'];

        // Several partials ask for the state of one render; they get one answer.
        if ($resultSet instanceof SearchResultSet) {
            $memoised = $this->memo->get($resultSet);
            if ($memoised !== null) {
                /** @var FormState $memoised */
                return $memoised;
            }
        }

        $state = $this->resolve($resultSet);
        if ($resultSet instanceof SearchResultSet) {
            $this->memo->set($resultSet, $state);
        }

        return $state;
    }

    /**
     * @return FormState
     */
    private function resolve(mixed $resultSet): array
    {
        $request = $this->resolveRequest();

        $pageId = 0;
        $languageId = 0;
        $pluginId = 0;

        if ($request instanceof ServerRequestInterface) {
            $arguments = SearchArguments::fromRequest($request);
            $pageId = $arguments->pageId;
            $languageId = $arguments->languageId;
            $pluginId = $this->pluginIdFromRequest($request);
        }

        $activeFilters = $resultSet instanceof SearchResultSet ? $this->activeFilters($resultSet) : [];
        $searchRequest = $resultSet instanceof SearchResultSet ? $resultSet->getUsedSearchRequest() : null;

        // Every middleware, the cache key and the permalinks read the arguments under
        // Protocol::NAMESPACE. Under a renamed vendor namespace they would all see an empty state
        // and every filter combination of the page would share one cache entry — so the page
        // refuses to render, loudly, rather than run with the protection silently off.
        if ($searchRequest instanceof SearchRequest && $searchRequest->getArgumentNamespace() !== Protocol::NAMESPACE) {
            throw new PluginNamespaceException(sprintf(
                'solr_stateful_search reads EXT:solr\'s arguments under "%s", but plugin.tx_solr.view.pluginNamespace is "%s". '
                . 'The guard, the free-text guard, the result cache and permalinks would see no arguments at all, so the search '
                . 'page refuses to render. Keep the default plugin namespace.',
                Protocol::NAMESPACE,
                $searchRequest->getArgumentNamespace(),
            ), 1790300102);
        }

        return [
            'pluginId' => $pluginId,
            'pageId' => $pageId,
            'languageId' => $languageId,
            // The visitor's own input, not the escaped Solr query the result set was built with.
            'q' => $searchRequest instanceof SearchRequest ? $searchRequest->getRawUserQuery() : '',
            // Carried so a facet click, page change or per-page change keeps the sorting.
            'sort' => $searchRequest instanceof SearchRequest ? $searchRequest->getSorting() : '',
            'permalinks' => $request instanceof ServerRequestInterface && SearchSettings::fromRequest($request)->permalinksEnabled,
            // The gate searched without this word; the template says so, with or without JavaScript.
            'droppedQ' => $request instanceof ServerRequestInterface && is_string($request->getAttribute(FreeTextGuardMiddleware::ATTRIBUTE_DROPPED_TERM))
                ? $request->getAttribute(FreeTextGuardMiddleware::ATTRIBUTE_DROPPED_TERM)
                : '',
            'keepFilters' => $searchRequest instanceof SearchRequest
                && $searchRequest->getContextTypoScriptConfiguration()?->getSearchKeepExistingParametersForNewSearches() === true,
            'activeFilters' => $activeFilters,
        ];
    }

    /**
     * @return list<ActiveFilter>
     */
    private function activeFilters(SearchResultSet $resultSet): array
    {
        $filters = [];

        foreach ($resultSet->getFacets()->getUsed() as $facet) {
            if (!$facet instanceof AbstractFacet) {
                continue;
            }

            foreach ($facet->getAllFacetItems()->getSelected() as $item) {
                if (!$item instanceof AbstractFacetItem) {
                    continue;
                }

                $value = (string)$item->getUriValue();

                $filters[] = [
                    'facet' => $facet->getName(),
                    'facetLabel' => $facet->getLabel(),
                    'value' => $value,
                    'flat' => $facet->getName() . ':' . $value,
                    'label' => $item->getLabel(),
                ];
            }
        }

        return $filters;
    }

}
