<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Configuration;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Instance-wide settings from the extension configuration (`ext_conf_template.txt`).
 *
 * @internal
 */
final class ExtensionSettings
{
    public const int DEFAULT_RESULT_CACHE_LIFETIME = 0;

    private ?int $configuredCacheLifetime = null;

    public function __construct(
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {
    }

    public function resultCacheLifetime(): int
    {
        return $this->configuredCacheLifetime ??= max(0, $this->read('resultCacheLifetime', self::DEFAULT_RESULT_CACHE_LIFETIME));
    }

    private function read(string $key, int $default): int
    {
        try {
            $value = $this->extensionConfiguration->get('solr_stateful_search', $key);
        } catch (\Throwable) {
            return $default;
        }

        return is_numeric($value) ? (int)$value : $default;
    }
}
