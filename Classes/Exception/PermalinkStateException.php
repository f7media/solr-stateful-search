<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Exception;

/**
 * A permalink could not be minted: no free key was left for the state, or the state hash was not
 * a sha256 digest.
 */
final class PermalinkStateException extends SolrStatefulSearchException
{
}
