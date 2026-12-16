<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Security;

/**
 * The input keying material the token keys are derived from.
 *
 * @internal
 */
interface EncryptionKeyProviderInterface
{
    public function get(): string;
}
