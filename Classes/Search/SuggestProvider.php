<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use ApacheSolrForTypo3\Solr\Domain\Search\Query\Query;
use F7Media\SolrStatefulSearch\Cache\CacheIdentifier;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Autocomplete terms, and the authority on which free-text terms are admissible.
 *
 * ## Why this does not use EXT:solr's SuggestService
 *
 * `SuggestService::getSuggestions()` calls `addTopResultsToSuggestions()` whenever
 * `showTopResults = 1`, and that runs a **full search per suggest call** — plus a second one when
 * the first returns nothing. Suggest fires on almost every keystroke, so that would increase Solr
 * load, which is the opposite of the point. What is actually needed is small: EXT:solr's suggest
 * is `facet.prefix` on the suggest field, so this asks Solr exactly that — one faceting query, no
 * document retrieval, no top results.
 *
 * ## Scoped like the search
 *
 * Every query is built by {@see ScopedQueryFactory}, so it carries the plugin's TypoScript and
 * FlexForm filters, the site hash and the visitor's access groups. Without that, autocomplete
 * would reveal the vocabulary of restricted documents and of other sites on the core, and the
 * free-text guard would admit words that exist only there.
 *
 * The same lookup tells {@see FreeTextVocabulary} whether a term's words are indexed
 * ({@see areIndexed()}).
 *
 * ## Cache
 *
 * Its own cache, keyed on the core and the built query itself (filters, main query, prefix, field,
 * order, limit) via {@see SolrCacheKey}, so two scopes or two languages never share an entry and a
 * TypoScript change produces new keys. Empty
 * results are cached too: a miss is exactly the case a keystroke-driven UI repeats most.
 *
 * @internal Not final only because tests replace it with a double.
 */
class SuggestProvider
{
    public const int MAX_TERMS = 10;

    public function __construct(
        private readonly SearchScopeFactory $scopeFactory,
        private readonly ScopedQueryFactory $queryFactory,
        private readonly CacheManager $cacheManager,
    ) {
    }

    /**
     * Completions for $input, most frequent first. For multi-word input the completion keeps the
     * words before the prefix, so what the visitor picks is the whole phrase.
     *
     * @return list<string>
     */
    public function suggest(ServerRequestInterface $request, int $pluginId, string $input, int $limit = self::MAX_TERMS): array
    {
        $input = self::normalize($input);
        $scope = $input === '' ? null : $this->scopeFactory->forRequest($request, $pluginId);

        if ($scope === null) {
            return [];
        }

        [$leading, $prefix] = $this->queryFactory->splitKeywords($scope->configuration, $input);

        if ($prefix === '') {
            return [];
        }

        $terms = $this->terms($scope, $input, $limit, false);

        return array_map(
            static fn (string $term): string => $leading === '' ? $term : $leading . ' ' . $term,
            $terms,
        );
    }

    /**
     * Whether every word is an indexed term in the scope of $pluginId, checked exactly: a prefix
     * query sorted by index order with one result returns the word itself if it exists. A
     * frequency-ordered top-N would reject real words that are prefixes of ten more frequent ones
     * (`vir` next to `virus`, `viral`, `virology`, …). One cached Solr query per word.
     *
     * The rule for when to ask is {@see FreeTextVocabulary}'s; this only looks the words up.
     *
     * @param list<string> $words Normalised ({@see normalize()}), non-empty.
     */
    public function areIndexed(ServerRequestInterface $request, int $pluginId, array $words): bool
    {
        $scope = $words === [] ? null : $this->scopeFactory->forRequest($request, $pluginId);

        if ($scope === null) {
            return false;
        }

        foreach ($words as $word) {
            if ($this->terms($scope, $word, 1, true) !== [$word]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function terms(SearchScope $scope, string $keywords, int $limit, bool $indexOrder): array
    {
        $query = $this->queryFactory->suggest(
            $scope->configuration,
            $scope->pageId,
            $scope->frontendUserGroupIds,
            $keywords,
            $limit,
            $indexOrder,
        );
        $field = $this->queryFactory->suggestField($scope->configuration);

        $cache = $this->cache();
        $entryId = SolrCacheKey::for($query, $scope->connection, 's');
        $cached = $cache?->get($entryId);

        if (is_array($cached)) {
            return array_values(array_filter($cached, 'is_string'));
        }

        try {
            $decoded = json_decode((string)$scope->connection->getReadService()->search($query)->getRawResponse(), true);
        } catch (\Throwable) {
            // Not cached: an unreachable Solr is transient, and caching the empty answer would
            // keep autocomplete dead for the cache lifetime after Solr is back.
            return [];
        }

        $terms = $this->extractTerms($decoded, $field);
        $cache?->set($entryId, $terms, [], CacheIdentifier::SUGGEST_LIFETIME);

        return $terms;
    }

    /**
     * Solr returns facet counts as a flat [term, count, term, count, …] list, or as a map when
     * asked for json.nl=map. Handle both rather than depend on a response-writer setting.
     *
     * @return list<string>
     */
    private function extractTerms(mixed $decoded, string $field): array
    {
        $raw = is_array($decoded) ? ($decoded['facet_counts']['facet_fields'][$field] ?? null) : null;

        if (!is_array($raw)) {
            return [];
        }

        $terms = [];

        if (array_is_list($raw)) {
            $counter = count($raw);
            for ($i = 0; $i < $counter; $i += 2) {
                if (is_string($raw[$i]) && $raw[$i] !== '') {
                    $terms[] = $raw[$i];
                }
            }

            return $terms;
        }

        foreach (array_keys($raw) as $term) {
            if (is_string($term) && $term !== '') {
                $terms[] = $term;
            }
        }

        return $terms;
    }

    /**
     * Lowercased, trimmed, whitespace collapsed. The suggest field is produced by a lowercasing
     * analyzer, so an unnormalised prefix silently matches nothing — which would read as "no
     * suggestions" rather than as a bug.
     */
    public static function normalize(string $value): string
    {
        return (string)preg_replace('/\s+/u', ' ', mb_strtolower(trim($value)));
    }

    private function cache(): ?FrontendInterface
    {
        try {
            return $this->cacheManager->getCache(CacheIdentifier::SUGGEST);
        } catch (\Throwable) {
            return null;
        }
    }
}
