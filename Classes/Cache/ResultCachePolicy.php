<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Cache;

use F7Media\SolrStatefulSearch\Event\ShouldCacheSearchResultEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\ConsumableNonce;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\CMS\Frontend\Cache\CacheInstruction;

/**
 * Decides whether the result cache may serve a request ({@see isEligible()}) and store its
 * response ({@see isStorable()}).
 *
 * Not eligible:
 *
 * - a logged-in frontend user (access groups change which documents match), a logged-in backend
 *   user, preview, a workspace — an editor's preview render must never reach the public;
 * - a frontend session holding anything besides EXT:solr's results-per-page, which the key
 *   covers ({@see SESSION_RESULTS_PER_PAGE}). Session data is per visitor and may be rendered
 *   into the page — EXT:solr's last searches, a cart, a wizard step;
 * - a request the core has told not to cache (`frontend.cache.instruction`);
 * - a request a {@see ShouldCacheSearchResultEvent} listener opts out.
 *
 * Not storable:
 *
 * - anything but a 200 with `text/html`: errors, redirects and challenges are per request;
 * - a response carrying `Set-Cookie`: a shared entry must never replay another visitor's cookie;
 * - a render after which the cache instruction forbids caching (content can decide while it
 *   renders, and the instruction object is shared with the render);
 * - a render that used the CSP nonce: a hit gets fresh CSP headers, so a nonce baked into the
 *   cached HTML would not match.
 *
 * @internal
 */
final readonly class ResultCachePolicy
{
    /**
     * The only frontend-session key the result cache key accounts for
     * ({@see ResultCacheKeyFactory}): EXT:solr's stored results-per-page.
     */
    public const string SESSION_RESULTS_PER_PAGE = 'tx_solr_resultsPerPage';

    public function __construct(
        private Context $context,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function isEligible(ServerRequestInterface $request): bool
    {
        if ($this->isLoggedIn('frontend.user')
            || $this->isLoggedIn('backend.user')
            || $this->hasUnkeyedSessionData($request)
            || $this->isPreview()
            || (int)$this->context->getPropertyFromAspect('workspace', 'id', 0) !== 0
            || !$this->cachingAllowed($request)
        ) {
            return false;
        }

        $event = new ShouldCacheSearchResultEvent($request);
        $this->eventDispatcher->dispatch($event);

        return $event->isCacheable();
    }

    public function isStorable(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 200
            || $response->hasHeader('Set-Cookie')
            || !str_contains($response->getHeaderLine('Content-Type'), 'text/html')
            || !$this->cachingAllowed($request)
        ) {
            return false;
        }

        $nonce = $request->getAttribute('nonce');

        return !$nonce instanceof ConsumableNonce || count($nonce) === 0;
    }

    private function hasUnkeyedSessionData(ServerRequestInterface $request): bool
    {
        $user = $request->getAttribute('frontend.user');

        if (!$user instanceof FrontendUserAuthentication) {
            return false;
        }

        $keys = array_map('strval', array_keys($user->getSession()->getData()));

        return array_diff($keys, [self::SESSION_RESULTS_PER_PAGE]) !== [];
    }

    private function cachingAllowed(ServerRequestInterface $request): bool
    {
        $instruction = $request->getAttribute('frontend.cache.instruction');

        return !$instruction instanceof CacheInstruction || $instruction->isCachingAllowed();
    }

    private function isPreview(): bool
    {
        return $this->context->hasAspect('frontend.preview')
            && $this->context->getPropertyFromAspect('frontend.preview', 'isPreview', false);
    }

    private function isLoggedIn(string $aspect): bool
    {
        return (bool)$this->context->getPropertyFromAspect($aspect, 'isLoggedIn', false);
    }
}
