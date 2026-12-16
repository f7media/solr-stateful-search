<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Notification: `tx_solr` keys were removed from a request. For logging and metrics — a listener
 * cannot change the outcome.
 *
 * - {@see StripReason::Legacy}: the legacy argument guard removed keys of the legacy grammar. On a
 *   GET the visitor is then redirected to the cleaned URL; on a state POST the keys are dropped
 *   from the body.
 * - {@see StripReason::Malformed}: the argument shape guard removed values EXT:solr's controller
 *   would throw on; the request renders without them.
 */
final readonly class SearchArgumentsStrippedEvent
{
    /**
     * @param list<string> $strippedArguments Top-level `tx_solr` keys that were removed.
     */
    public function __construct(
        public ServerRequestInterface $request,
        public array $strippedArguments,
        public StripReason $reason,
    ) {
    }
}
