<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Cache;

use F7Media\SolrStatefulSearch\Event\ModifyResultCacheKeyEvent;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

/**
 * Builds the result cache key for a state POST.
 *
 * Everything that changes the rendered result goes in, and all of it comes from the routed
 * request, never from the token: the token only has to prove it was minted for this request
 * ({@see \F7Media\SolrStatefulSearch\Security\RequestBinding}), after which the request itself is
 * the authority on where the render will land.
 *
 *  - the canonical search state (filters grouped and sorted, duplicates removed),
 *  - site, routed page, page type and language — so two pages, or two renderings of one page,
 *    never share an entry,
 *  - every other routed argument of the page — route-enhancer arguments and the query string,
 *    minus `tx_solr`. The page render depends on them (another plugin's cHash-free parameters,
 *    for instance), so without them a state posted to `/search?tx_other[x]=…` would store that
 *    variant under the key every plain `/search` visitor hits,
 *  - the plugin instance, whose FlexForm scopes the search,
 *  - the results-per-page EXT:solr keeps in the visitor's session. EXT:solr applies a stored
 *    per-page value to every later search of that visitor, anonymous or not, so without it one
 *    visitor's 50-per-page render would be served to the next visitor asking for page 2,
 *  - whatever {@see ModifyResultCacheKeyEvent} listeners add.
 *
 * @internal
 */
final class ResultCacheKeyFactory
{
    public function __construct(
        private readonly SearchStateCanonicalizer $canonicalizer,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @param array<array-key, mixed> $state The `tx_solr` arguments the render uses: the POST body,
     *                                       or a permalink's stored arguments.
     */
    public function forRequest(ServerRequestInterface $request, SearchArguments $arguments, int $pluginId, array $state): string
    {
        $parts = [
            'state' => $this->canonicalizer->canonicalize($state, $arguments->pageId, $arguments->languageId, $pluginId),
            'site' => $arguments->siteIdentifier,
            'page' => $arguments->pageId,
            'type' => $arguments->pageType,
            'language' => $arguments->languageId,
            'plugin' => $pluginId,
            'routeArguments' => $this->routeArguments($request),
            'sessionPerPage' => $this->sessionPerPage($request),
        ];

        $event = new ModifyResultCacheKeyEvent($request, $parts);
        $this->eventDispatcher->dispatch($event);
        $parts = $event->getParts();
        ksort($parts);

        return 'r' . hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function routeArguments(ServerRequestInterface $request): array
    {
        $routing = $request->getAttribute('routing');

        if (!$routing instanceof PageArguments) {
            return [];
        }

        $arguments = $routing->getArguments();
        unset($arguments[Protocol::NAMESPACE]);

        return $this->sortRecursively($arguments);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private function sortRecursively(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortRecursively($item);
            }
        }
        ksort($value);

        return $value;
    }

    private function sessionPerPage(ServerRequestInterface $request): int
    {
        $user = $request->getAttribute('frontend.user');

        if (!$user instanceof FrontendUserAuthentication) {
            return 0;
        }

        $value = $user->getKey('ses', ResultCachePolicy::SESSION_RESULTS_PER_PAGE);

        return is_numeric($value) ? (int)$value : 0;
    }
}
