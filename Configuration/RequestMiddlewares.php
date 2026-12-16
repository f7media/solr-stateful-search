<?php

declare(strict_types=1);

use F7Media\SolrStatefulSearch\Middleware\ActionEndpointMiddleware;
use F7Media\SolrStatefulSearch\Middleware\ArgumentShapeGuardMiddleware;
use F7Media\SolrStatefulSearch\Middleware\FreeTextGuardMiddleware;
use F7Media\SolrStatefulSearch\Middleware\LegacyArgumentGuardMiddleware;
use F7Media\SolrStatefulSearch\Middleware\PermalinkResolverMiddleware;
use F7Media\SolrStatefulSearch\Middleware\RangeArgumentNormalizerMiddleware;
use F7Media\SolrStatefulSearch\Middleware\ResultCacheMiddleware;

/**
 * Inbound order, outermost first:
 *
 *   typo3/cms-frontend/prepare-tsfe-rendering    site, language, routing, frontend.typoscript exist
 *   → action-endpoint                            origin check, admission, suggest; first, so admission
 *                                                covers everything below, cache hits included
 *   → range-argument-normalizer                  composes range filters before the guard sees them
 *   → legacy-argument-guard                      closes the GET grammar, checks state POSTs
 *   → argument-shape-guard                       drops values the vendor controller throws on,
 *                                                guard on or off (after the guard: its redirect
 *                                                is the cheaper answer where it applies)
 *   → permalink-resolver                         injects a permalink's state (after the guard,
 *                                                whose GET allowlist must not see it)
 *   → free-text-guard                            gates tx_solr[q], so the cache keys on the
 *                                                effective query
 *   → … typo3/cms-frontend/csp-headers
 *   → result-cache                               inside csp-headers, so a hit leaves through it
 *                                                and gets fresh CSP headers
 *   → typo3/cms-core/response-propagation → page rendering
 *
 * `prepare-tsfe-rendering` and `csp-headers` are marked @internal in TYPO3 14.3; there is no
 * public anchor that guarantees `frontend.typoscript`. A functional test resolves the stack and
 * asserts this order, so a core change shows up as a red test rather than a silent reorder.
 */
return [
    'frontend' => [
        'f7media/solr-stateful-search/action-endpoint' => [
            'target' => ActionEndpointMiddleware::class,
            'after' => [
                'typo3/cms-frontend/prepare-tsfe-rendering',
            ],
        ],
        'f7media/solr-stateful-search/range-argument-normalizer' => [
            'target' => RangeArgumentNormalizerMiddleware::class,
            'after' => [
                'f7media/solr-stateful-search/action-endpoint',
            ],
        ],
        'f7media/solr-stateful-search/legacy-argument-guard' => [
            'target' => LegacyArgumentGuardMiddleware::class,
            'after' => [
                'f7media/solr-stateful-search/range-argument-normalizer',
            ],
        ],
        'f7media/solr-stateful-search/argument-shape-guard' => [
            'target' => ArgumentShapeGuardMiddleware::class,
            'after' => [
                'f7media/solr-stateful-search/legacy-argument-guard',
            ],
        ],
        'f7media/solr-stateful-search/permalink-resolver' => [
            'target' => PermalinkResolverMiddleware::class,
            'after' => [
                'f7media/solr-stateful-search/argument-shape-guard',
            ],
        ],
        'f7media/solr-stateful-search/free-text-guard' => [
            'target' => FreeTextGuardMiddleware::class,
            'after' => [
                'f7media/solr-stateful-search/permalink-resolver',
            ],
        ],
        'f7media/solr-stateful-search/result-cache' => [
            'target' => ResultCacheMiddleware::class,
            'after' => [
                'f7media/solr-stateful-search/free-text-guard',
                'typo3/cms-frontend/csp-headers',
            ],
            'before' => [
                'typo3/cms-core/response-propagation',
            ],
        ],
    ],
];
