<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Exception;

use RuntimeException;

/**
 * Base of every exception this extension throws, so a site can catch them in one place.
 */
abstract class SolrStatefulSearchException extends RuntimeException
{
}
