<?php

declare(strict_types=1);

use F7Media\SolrStatefulSearch\Cache\CacheIdentifier;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;

defined('TYPO3') || die();

// Cache holding rendered search responses, keyed on the canonicalised search state.
//
// The lifetime is not set here: ResultCacheMiddleware passes it on every write, from the
// extension configuration (ExtensionSettings::resultCacheLifetime()). The default below only
// applies to writes that do not pass one.
//
// Group `pages`: results are a function of the Solr index rather than of TYPO3 content, so no
// group is strictly correct. `pages` is the conservative choice — an editor clearing the page
// cache after publishing expects search output to refresh too.
if (!is_array($GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations'][CacheIdentifier::RESULTS] ?? null)) {
    $GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations'][CacheIdentifier::RESULTS] = [
        'frontend' => VariableFrontend::class,
        'backend' => Typo3DatabaseBackend::class,
        'options' => [
            'defaultLifetime' => 300,
            // Entries are whole rendered pages, so they are large and highly compressible.
            // This bounds the size of each row, not the number of rows: a scraper walking
            // distinct combinations creates one row each, and the lifetime only marks them
            // expired — the database backend deletes nothing on the request path. What bounds
            // the table is the caching framework's garbage collection task and, better, a
            // backend with a memory limit; see the Hardening chapter of the manual.
            'compression' => true,
        ],
        'groups' => ['pages'],
    ];
}

// Suggest vocabulary and range bounds: term lists per scoped prefix query, the exact-term checks of
// the free-text guard, and the bounds of numeric range facets (10 minutes). Separate from the result
// cache: entries are tiny, embed no token, and may live for an hour; flushing page caches after an
// edit does not invalidate the index vocabulary, so no `pages` group.
if (!is_array($GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations'][CacheIdentifier::SUGGEST] ?? null)) {
    $GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations'][CacheIdentifier::SUGGEST] = [
        'frontend' => VariableFrontend::class,
        'backend' => Typo3DatabaseBackend::class,
        'options' => [
            'defaultLifetime' => CacheIdentifier::SUGGEST_LIFETIME,
        ],
        'groups' => ['system'],
    ];
}
