<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Support;

use F7Media\SolrStatefulSearch\Configuration\ExtensionSettings;
use F7Media\SolrStatefulSearch\Search\PluginRecordFinder;
use F7Media\SolrStatefulSearch\Security\EncryptionKeyProviderInterface;
use F7Media\SolrStatefulSearch\Security\TokenService;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Builds the security-layer collaborators most middleware and security unit tests need, wired
 * with test doubles: a fixed encryption key ({@see FixedEncryptionKeyProvider}), a mocked
 * `ExtensionConfiguration`, and a {@see MockClock} the test controls directly instead of racing
 * the system clock.
 *
 * Mixed into a `TestCase`/`UnitTestCase`, so it can use `$this->createMock()`.
 */
trait SecurityFixturesTrait
{
    protected function encryptionKeyProvider(string $key = 'unit-test-encryption-key-0123456789'): EncryptionKeyProviderInterface
    {
        return new FixedEncryptionKeyProvider($key);
    }

    protected function clock(int $timestamp = 1_700_000_000): MockClock
    {
        return new MockClock('@' . $timestamp);
    }

    protected function extensionSettings(?int $resultCacheLifetime = null): ExtensionSettings
    {
        $values = [
            'resultCacheLifetime' => $resultCacheLifetime,
        ];

        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturnCallback(
            static function (string $extension, string $path = '') use ($values): mixed {
                return $values[$path] ?? null;
            },
        );

        return new ExtensionSettings($extensionConfiguration);
    }

    protected function tokenService(
        ?ClockInterface $clock = null,
        ?EncryptionKeyProviderInterface $encryptionKeyProvider = null,
    ): TokenService {
        return new TokenService(
            $encryptionKeyProvider ?? $this->encryptionKeyProvider(),
            $clock ?? $this->clock(),
        );
    }

    /**
     * A finder over a connection pool that must stay untouched: a request without a posted plugin
     * id (or with id 0) is answered without a query, so a test using this double also proves that.
     */
    protected function pluginRecordFinder(): PluginRecordFinder
    {
        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects($this->never())->method('getQueryBuilderForTable');

        return new PluginRecordFinder($connectionPool);
    }
}
