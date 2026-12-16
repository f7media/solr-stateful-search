<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Configuration;

use F7Media\SolrStatefulSearch\Configuration\ExtensionSettings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

final class ExtensionSettingsTest extends TestCase
{
    #[Test]
    public function defaultsApplyWhenNothingIsConfigured(): void
    {
        $subject = $this->subject([]);

        self::assertSame(0, $subject->resultCacheLifetime(), 'the result cache is off by default');
    }

    #[Test]
    public function configuredValuesAreUsed(): void
    {
        $subject = $this->subject(['resultCacheLifetime' => 120]);

        self::assertSame(120, $subject->resultCacheLifetime());
    }

    #[Test]
    public function resultCacheLifetimeIsNotCapped(): void
    {
        $subject = $this->subject(['resultCacheLifetime' => 5000]);

        self::assertSame(5000, $subject->resultCacheLifetime());
    }

    #[Test]
    public function negativeResultCacheLifetimeFloorsAtZero(): void
    {
        $subject = $this->subject(['resultCacheLifetime' => -50]);

        self::assertSame(0, $subject->resultCacheLifetime());
    }

    #[Test]
    public function nonNumericConfigurationFallsBackToTheDefault(): void
    {
        $subject = $this->subject(['resultCacheLifetime' => 'also-not']);

        self::assertSame(ExtensionSettings::DEFAULT_RESULT_CACHE_LIFETIME, $subject->resultCacheLifetime());
    }

    #[Test]
    public function numericStringConfigurationIsCastToInt(): void
    {
        $subject = $this->subject(['resultCacheLifetime' => '120']);

        self::assertSame(120, $subject->resultCacheLifetime());
    }

    #[Test]
    public function extensionConfigurationThrowingFallsBackToTheDefault(): void
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willThrowException(
            new ExtensionConfigurationExtensionNotConfiguredException('not configured', 1),
        );

        $subject = new ExtensionSettings($extensionConfiguration);

        self::assertSame(ExtensionSettings::DEFAULT_RESULT_CACHE_LIFETIME, $subject->resultCacheLifetime());
    }

    /**
     * @param array<string, mixed> $values
     */
    private function subject(array $values): ExtensionSettings
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturnCallback(
            static function (string $extension, string $path = '') use ($values): mixed {
                return $values[$path] ?? null;
            },
        );

        return new ExtensionSettings($extensionConfiguration);
    }
}
