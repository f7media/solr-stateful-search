<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Http;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Routing\PageArguments;

/**
 * Writes a changed search state back into a request, so that every later middleware and EXT:solr's
 * controller see the same state.
 *
 * In the body that is one parsed-body update. In the query it is two, because
 * Extbase does not read a plugin's GET arguments from `getQueryParams()`: `RequestBuilder` takes
 * them from the `routing` attribute (`PageArguments::get($pluginNamespace)`), which page
 * resolution built from the original URL. A middleware that only calls `withQueryParams()`
 * changes what later middlewares see, while the vendor controller still receives the original
 * arguments. So both are replaced together: the query params, and a `PageArguments` whose
 * dynamic arguments are the new query.
 *
 * Route and static arguments stay as they were; the page cache identifier was computed before
 * this runs and is not affected (the `tx_solr` namespace is cHash-excluded anyway).
 *
 * @internal
 */
final class QueryArguments
{
    /**
     * Replaces `tx_solr` in the query; an empty state removes it.
     *
     * @param array<array-key, mixed> $state
     */
    public static function withSearchState(ServerRequestInterface $request, array $state): ServerRequestInterface
    {
        return self::replace($request, self::querySetting($request->getQueryParams(), $state));
    }

    /**
     * Replaces `tx_solr` in the parsed body.
     *
     * @param array<array-key, mixed> $state
     */
    public static function withBodySearchState(ServerRequestInterface $request, array $state): ServerRequestInterface
    {
        $body = (array)$request->getParsedBody();
        $body[Protocol::NAMESPACE] = $state;

        return $request->withParsedBody($body);
    }

    /**
     * $queryParams with `tx_solr` set to $state, or without it when $state is empty.
     *
     * @param array<array-key, mixed> $queryParams
     * @param array<array-key, mixed> $state
     * @return array<array-key, mixed>
     */
    public static function querySetting(array $queryParams, array $state): array
    {
        if ($state === []) {
            unset($queryParams[Protocol::NAMESPACE]);
        } else {
            $queryParams[Protocol::NAMESPACE] = $state;
        }

        return $queryParams;
    }

    /**
     * @param array<array-key, mixed> $queryParams The complete new query, not only `tx_solr`.
     */
    public static function replace(ServerRequestInterface $request, array $queryParams): ServerRequestInterface
    {
        $request = $request->withQueryParams($queryParams);
        $routing = $request->getAttribute('routing');

        if (!$routing instanceof PageArguments) {
            return $request;
        }

        return $request->withAttribute('routing', new PageArguments(
            $routing->getPageId(),
            $routing->getPageType(),
            $routing->getRouteArguments(),
            $routing->getStaticArguments(),
            $queryParams,
        ));
    }
}
