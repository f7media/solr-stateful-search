<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Middleware;

use F7Media\SolrStatefulSearch\Cache\CachedResponse;
use F7Media\SolrStatefulSearch\Cache\CacheIdentifier;
use F7Media\SolrStatefulSearch\Cache\ResultCacheKeyFactory;
use F7Media\SolrStatefulSearch\Cache\ResultCachePolicy;
use F7Media\SolrStatefulSearch\Configuration\ExtensionSettings;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\Search\PluginRecordFinder;
use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Serves repeated searches from cache, skipping both Solr and the Fluid render.
 *
 * In: a resolved permalink GET ({@see PermalinkResolverMiddleware}), or a state POST without
 * `tx_solr` in the query string whose plugin field names a results plugin on the routed page
 * ({@see PluginRecordFinder::verifiedOnPage()}). Everything else passes through untouched, so a
 * POST to a page without a search stores nothing.
 *
 * Out: `X-Latch-Cache: hit` (served from cache, the rest of the stack never runs), `miss` (rendered
 * and stored) or `bypass` (rendered, not storable: see {@see ResultCachePolicy::isStorable()}, or a
 * body the canonical key does not cover). No header when the request was not eligible.
 *
 * Key: {@see ResultCacheKeyFactory}. Eligibility: {@see ResultCachePolicy}. Entry: {@see CachedResponse}.
 * Lifetime: {@see ExtensionSettings::resultCacheLifetime()}; 0 turns the cache off.
 *
 * @see Documentation/Developer/Architecture.rst, section "Result cache"
 * @internal
 */
final readonly class ResultCacheMiddleware implements MiddlewareInterface
{
    public function __construct(
        private CacheManager $cacheManager,
        private PluginRecordFinder $pluginRecordFinder,
        private ResultCacheKeyFactory $keyFactory,
        private ResultCachePolicy $policy,
        private SearchStateCanonicalizer $canonicalizer,
        private ExtensionSettings $extensionSettings,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $arguments = SearchArguments::fromRequest($request);
        $permalink = PermalinkResolverMiddleware::fromRequest($request);
        $isPermalink = $permalink !== null && $request->getMethod() === 'GET';

        if (!$isPermalink && (!$arguments->isStatePost() || $arguments->hasQueryArguments())) {
            return $handler->handle($request);
        }

        $cache = $this->cache();
        $lifetime = $this->extensionSettings->resultCacheLifetime();

        // Off (the default) costs nothing: no header, no query.
        if ($cache === null || $lifetime <= 0) {
            return $handler->handle($request);
        }

        if ($isPermalink) {
            // The resolver checked site, page and language; the stored state is the whole search.
            $pluginId = $permalink->pluginId;
            $state = $permalink->state ?? [];
        } else {
            $state = $arguments->bodyArguments ?? [];
            if (!$this->isCoveredByTheKey($arguments, $state)) {
                return $handler->handle($request)->withHeader(Protocol::HEADER_CACHE, Protocol::CACHE_BYPASS);
            }

            // Only a form of a results plugin on this page is worth an entry: without this, a POST
            // to any page of the site would store that page once per made-up state.
            $pluginId = $this->pluginRecordFinder->verifiedOnPage($arguments->postedPluginId ?? 0, $arguments->pageId);
            if ($pluginId === 0) {
                return $handler->handle($request);
            }
        }

        if (!$this->policy->isEligible($request)) {
            return $handler->handle($request);
        }

        $entryId = $this->keyFactory->forRequest($request, $arguments, $pluginId, $state);
        $cached = CachedResponse::fromCacheEntry($cache->get($entryId));

        if ($cached !== null) {
            return $cached->toResponse($this->responseFactory, $this->streamFactory);
        }

        $response = $handler->handle($request);

        if (!$this->policy->isStorable($request, $response)) {
            return $response->withHeader(Protocol::HEADER_CACHE, Protocol::CACHE_BYPASS);
        }

        $entry = CachedResponse::fromResponse($response);
        $cache->set($entryId, $entry->toCacheEntry(), [], $lifetime);

        return $entry->withFreshBody($response, $this->streamFactory)
            ->withHeader(Protocol::HEADER_CACHE, Protocol::CACHE_MISS);
    }

    /**
     * The canonical key covers only what a search form posts. A body field outside
     * {@see Protocol::BODY_FIELDS} may be another plugin's input on the same page, rendered into the
     * shared page; a `tx_solr` key outside the allowlist changes EXT:solr's render; a value shape
     * the vendor controller throws on is never a render worth keeping. With the guards on, the last
     * two never reach this middleware; the check holds for a stack without them.
     *
     * @param array<array-key, mixed> $state
     */
    private function isCoveredByTheKey(SearchArguments $arguments, array $state): bool
    {
        return $arguments->foreignBodyFields === []
            && !$this->canonicalizer->hasForeignArguments($state)
            && $this->canonicalizer->isWellFormed($state);
    }

    private function cache(): ?FrontendInterface
    {
        try {
            return $this->cacheManager->getCache(CacheIdentifier::RESULTS);
        } catch (\Throwable) {
            // A missing cache configuration must not take searching down.
            return null;
        }
    }
}
