<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Security;

use F7Media\SolrStatefulSearch\Exception\ConfigurationException;

/**
 * The input keying material for token keys: TYPO3's `SYS.encryptionKey`.
 *
 * A service rather than a `$GLOBALS` read inside the token service, so tests inject a key
 * instead of mutating global state, and the token service never sees where the key lives.
 *
 * @internal
 */
final class EncryptionKeyProvider implements EncryptionKeyProviderInterface
{
    public function get(): string
    {
        $key = $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '';

        if (!is_string($key) || $key === '') {
            throw new ConfigurationException(
                'No encryption key available. Set TYPO3_CONF_VARS[SYS][encryptionKey].',
                1790238302,
            );
        }

        return $key;
    }
}
