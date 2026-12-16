<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Event;

/**
 * Why {@see SearchArgumentsStrippedEvent} removed `tx_solr` keys from a request.
 */
enum StripReason: string
{
    /** Keys of the legacy grammar: not allowed on this request at all (legacy argument guard). */
    case Legacy = 'legacy';

    /** Values of a shape EXT:solr's controller would throw on (argument shape guard). */
    case Malformed = 'malformed';
}
