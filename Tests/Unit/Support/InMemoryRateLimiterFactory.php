<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Support;

use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use TYPO3\CMS\Core\RateLimiter\RateLimiterFactoryInterface;

/**
 * TYPO3's limiter factory over Symfony's in-memory storage instead of the caching framework, and
 * counting the limiters it hands out, so a test can tell "never asked" from "asked, accepted".
 */
final class InMemoryRateLimiterFactory implements RateLimiterFactoryInterface
{
    public int $limitersCreated = 0;

    private readonly InMemoryStorage $storage;

    public function __construct()
    {
        $this->storage = new InMemoryStorage();
    }

    public function create(?string $key = null): LimiterInterface
    {
        throw new \LogicException('Not used by the listener.', 1790300001);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function createLimiter(array $config, ?string $key = null): LimiterInterface
    {
        ++$this->limitersCreated;

        return new RateLimiterFactory($config, $this->storage)->create($key);
    }

    /**
     * @param array<string, mixed> $configuration
     */
    public function createRequestBasedLimiter(ServerRequestInterface $request, array $configuration): LimiterInterface
    {
        throw new \LogicException('Not used by the listener.', 1790300002);
    }

    public function createLoginRateLimiter(ServerRequestInterface $request, string $loginType): LimiterInterface
    {
        throw new \LogicException('Not used by the listener.', 1790300003);
    }
}
