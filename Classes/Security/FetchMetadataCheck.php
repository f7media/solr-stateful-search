<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Security;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\NormalizedParams;

/**
 * Reads the browser's fetch metadata: `Sec-Fetch-Site`, or, from browsers that do not send it,
 * `Origin` compared with the request's own scheme, host and port. The comparison uses
 * `NormalizedParams`, which honours the configured reverse proxies — never the raw `Host` header.
 *
 * It stops other sites from using a visitor's browser
 * against this one; it does not stop a scripted client, which sets any header it likes.
 *
 * @internal
 */
final readonly class FetchMetadataCheck
{
    public function evaluate(ServerRequestInterface $request): FetchSite
    {
        $fetchSite = strtolower($request->getHeaderLine('Sec-Fetch-Site'));

        if ($fetchSite !== '') {
            return $fetchSite === 'same-origin' ? FetchSite::SameOrigin : FetchSite::CrossOrigin;
        }

        $origin = $request->getHeaderLine('Origin');

        if ($origin === '') {
            return FetchSite::Unknown;
        }

        $normalizedParams = $request->getAttribute('normalizedParams');

        if (!$normalizedParams instanceof NormalizedParams) {
            return FetchSite::CrossOrigin;
        }

        return strtolower(rtrim($origin, '/')) === strtolower($normalizedParams->getRequestHost())
            ? FetchSite::SameOrigin
            : FetchSite::CrossOrigin;
    }
}
