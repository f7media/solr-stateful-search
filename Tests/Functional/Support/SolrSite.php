<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Support;

/**
 * What every functional test site shares: the encryption key the tokens are derived from, and the
 * read connection to the test Solr core (`TYPO3_SOLR_HOST`, `LATCH_SOLR_CORE` override the ddev
 * defaults in CI).
 */
final class SolrSite
{
    public const string ENCRYPTION_KEY = 'latch-functional-test-key-not-secret';

    /**
     * A site configuration with one English language reading from the test core.
     *
     * @return array<string, mixed>
     */
    public static function configuration(int $rootPageId, string $base): array
    {
        return [
            'rootPageId' => $rootPageId,
            'base' => $base,
            'languages' => [[
                'languageId' => 0,
                'title' => 'English',
                'locale' => 'en_US.UTF-8',
                'base' => '/',
                'solr_core_read' => getenv('LATCH_SOLR_CORE') ?: 'core_en',
            ]],
            'solr_enabled_read' => true,
            'solr_scheme_read' => 'http',
            'solr_host_read' => getenv('TYPO3_SOLR_HOST') ?: 'solr',
            'solr_port_read' => 8983,
            'solr_path_read' => '/',
            'solr_use_write_connection' => false,
        ];
    }
}
