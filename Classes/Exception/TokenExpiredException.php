<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Exception;

use F7Media\SolrStatefulSearch\Security\TokenClaims;

/**
 * The token is authentic but older than the token TTL.
 *
 * Carries the authenticated claims, so a caller can still check the binding before treating the
 * request as a stale tab rather than as a token carried somewhere else.
 */
final class TokenExpiredException extends SecurityException
{
    public function __construct(
        string $message,
        int $code,
        public readonly ?TokenClaims $claims = null,
    ) {
        parent::__construct($message, $code);
    }
}
