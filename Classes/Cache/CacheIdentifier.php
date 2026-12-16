<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Cache;

/**
 * Identifiers of the two caches this extension registers in `ext_localconf.php`.
 *
 * @internal
 */
final class CacheIdentifier
{
    /** Rendered search responses, keyed on the canonical state ({@see ResultCacheKeyFactory}). */
    public const string RESULTS = 'solr_stateful_search_results';

    /** Suggest term lists, the free-text guard's exact-term checks, and range-facet bounds. */
    public const string SUGGEST = 'solr_stateful_search_suggest';

    /** Default lifetime of a suggest entry, in seconds. */
    public const int SUGGEST_LIFETIME = 3600;

    /** Lifetime of cached range-facet bounds, in seconds: short, so a reindex shows up soon. */
    public const int BOUNDS_LIFETIME = 600;
}
