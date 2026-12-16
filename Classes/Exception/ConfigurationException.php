<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Exception;

/**
 * The installation cannot do what was asked: no encryption key, no computed TypoScript on the
 * request, or the encryption library failing. A setup problem, not a visitor's input.
 */
final class ConfigurationException extends SolrStatefulSearchException
{
}
