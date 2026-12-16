<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Exception;

/**
 * A token did not verify. The subclass says why.
 */
abstract class SecurityException extends SolrStatefulSearchException
{
}
