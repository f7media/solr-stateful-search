<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Security;

use F7Media\SolrStatefulSearch\Http\SearchArguments;

/**
 * Whether a suggestion token was minted for the site and language of the request. Not for the
 * page: the suggester answers on any page that carries a search box, and the picked term is
 * submitted to the search page.
 *
 * @internal
 */
final class RequestBinding
{
    public function isBoundTo(TokenClaims $claims, SearchArguments $arguments): bool
    {
        if ($arguments->siteIdentifier === '' || $claims->siteIdentifier !== $arguments->siteIdentifier) {
            return false;
        }

        return $claims->languageId === $arguments->languageId;
    }
}
