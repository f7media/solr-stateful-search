<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatched before the result cache is consulted for an eligible state POST.
 *
 * A listener that knows the response depends on something the cache key does not capture (a
 * cookie, a header, an A/B bucket) disables caching for the request. The built-in exclusions —
 * logged-in frontend or backend user, preview, workspace, core cache instruction — have already
 * been applied when this is dispatched.
 */
final class ShouldCacheSearchResultEvent
{
    private bool $cacheable = true;

    public function __construct(
        public readonly ServerRequestInterface $request,
    ) {
    }

    public function disableCaching(): void
    {
        $this->cacheable = false;
    }

    public function isCacheable(): bool
    {
        return $this->cacheable;
    }
}
