<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Support;

use F7Media\SolrStatefulSearch\Security\EncryptionKeyProviderInterface;

/**
 * Returns a fixed key instead of reading `$GLOBALS['TYPO3_CONF_VARS']`, so token tests inject
 * key material rather than mutating global state.
 */
final readonly class FixedEncryptionKeyProvider implements EncryptionKeyProviderInterface
{
    public function __construct(
        private string $key = 'unit-test-encryption-key-0123456789',
    ) {
    }

    public function get(): string
    {
        return $this->key;
    }
}
