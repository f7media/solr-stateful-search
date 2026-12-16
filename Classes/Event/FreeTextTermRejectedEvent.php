<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Notification: in suggest mode, a free-text term was neither backed by a suggestion token nor
 * found in the index vocabulary, and was dropped from the search. For logging and metrics — a
 * listener cannot change the outcome.
 */
final readonly class FreeTextTermRejectedEvent
{
    public function __construct(
        public ServerRequestInterface $request,
        public string $term,
    ) {
    }
}
