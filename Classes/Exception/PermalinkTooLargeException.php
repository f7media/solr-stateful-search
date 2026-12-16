<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Exception;

/**
 * The state to share exceeds what a permalink stores. Every distinct state is a database row, so
 * the size of each one is bounded, not only their number.
 */
final class PermalinkTooLargeException extends SolrStatefulSearchException
{
}
