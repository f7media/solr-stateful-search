<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Security;

/**
 * What a request's `Sec-Fetch-Site` or `Origin` header says about where it was sent from.
 *
 * @internal
 */
enum FetchSite
{
    /** Positive evidence: sent by a page of this site. */
    case SameOrigin;

    /** Positive evidence: sent by another site. */
    case CrossOrigin;

    /** Neither header present. */
    case Unknown;
}
