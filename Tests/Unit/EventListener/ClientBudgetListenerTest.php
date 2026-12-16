<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\EventListener;

use F7Media\SolrStatefulSearch\Event\BeforeSearchRequestIsHandledEvent;
use F7Media\SolrStatefulSearch\EventListener\ClientBudgetListener;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\InMemoryRateLimiterFactory;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingLogger;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\Http\ServerRequest;

/**
 * The per-address search budget: counting, the 429 with `Retry-After`, and the addresses that
 * are never limited because they are a proxy's.
 */
final class ClientBudgetListenerTest extends TestCase
{
    use RequestFactoryTrait;

    private InMemoryRateLimiterFactory $factory;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->factory = new InMemoryRateLimiterFactory();
        $this->logger = new RecordingLogger();
    }

    #[Test]
    public function disabledBudgetNeitherLimitsNorAsksTheFactory(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1', enabled: false));
        }

        self::assertSame(0, $this->factory->limitersCreated);
    }

    #[Test]
    public function theRequestsWithinTheLimitPassAndTheNextOneGets429(): void
    {
        for ($i = 1; $i <= 3; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1'), 'request ' . $i);
        }

        $response = $this->dispatch('203.0.113.1');

        self::assertNotNull($response);
        self::assertSame(429, $response->getStatusCode());
        self::assertMatchesRegularExpression('/^[0-9]+$/', $response->getHeaderLine('Retry-After'));
        self::assertGreaterThanOrEqual(1, (int)$response->getHeaderLine('Retry-After'));
    }

    #[Test]
    public function anotherAddressIsUnaffected(): void
    {
        for ($i = 1; $i <= 4; ++$i) {
            $this->dispatch('203.0.113.1');
        }

        self::assertNull($this->dispatch('203.0.113.2'));
    }

    #[Test]
    public function suggestIsNeverCounted(): void
    {
        for ($i = 1; $i <= 20; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1', action: Protocol::ACTION_SUGGEST));
        }

        self::assertSame(0, $this->factory->limitersCreated);
        for ($i = 1; $i <= 3; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1'), 'search ' . $i);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unlimitedAddressProvider(): array
    {
        return [
            'private' => ['10.0.0.5'],
            'loopback v4' => ['127.0.0.1'],
            'loopback v6' => ['::1'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('unlimitedAddressProvider')]
    public function nonPublicAddressesAreNotLimitedAndLogOneWarning(string $address): void
    {
        for ($i = 1; $i <= 6; ++$i) {
            self::assertNull($this->dispatch($address, limit: 3), 'request ' . $i);
            if ($i === 1) {
                self::assertCount(1, $this->logger->messages('warning'), 'one warning for the first request');
            }
        }

        self::assertSame(0, $this->factory->limitersCreated);
        self::assertStringContainsString('clientBudget', $this->logger->messages('warning')[0]);
    }

    /**
     * @phpstan-impure the limiter counts, so the same call answers differently over time
     */
    private function dispatch(string $address, bool $enabled = true, int $limit = 3, ?string $action = null): ?ResponseInterface
    {
        $listener = new ClientBudgetListener($this->factory, new ResponseFactory(), $this->logger);
        $event = new BeforeSearchRequestIsHandledEvent($this->requestFrom($address, $enabled, $limit), $action);
        $listener($event);

        return $event->getResponse();
    }

    private function requestFrom(string $address, bool $enabled, int $limit): ServerRequestInterface
    {
        $setup = $this->searchSettingsSetup(['clientBudget.' => ['enabled' => $enabled ? '1' : '0', 'limit' => (string)$limit, 'interval' => '60']]);
        $serverParams = $address === '' ? [] : ['REMOTE_ADDR' => $address];

        return $this->routedRequest(method: 'POST', typoScriptSetup: $setup)->withAttribute(
            'normalizedParams',
            NormalizedParams::createFromRequest(new ServerRequest('https://example.test/search', 'POST', 'php://input', [], $serverParams), []),
        );
    }
}
