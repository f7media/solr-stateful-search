<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Exception;

/**
 * The token is malformed, was tampered with, could not be decrypted, or is of another type than
 * the one expected. Retrying cannot help.
 */
final class TokenInvalidException extends SecurityException
{
}
