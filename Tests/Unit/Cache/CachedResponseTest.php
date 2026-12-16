<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Cache;

use F7Media\SolrStatefulSearch\Cache\CachedResponse;
use F7Media\SolrStatefulSearch\Http\Protocol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\Http\StreamFactory;

final class CachedResponseTest extends TestCase
{
    /**
     * A hit answers with the header set of the render — security headers a site sets through
     * `config.additionalHeaders` included — except what belongs to one connection or one request:
     * CSP (the core adds a fresh one), Content-Length, Cache-Control (the hit's own).
     */
    #[Test]
    public function aHitReplaysTheRenderHeadersExceptConnectionAndRequestSpecificOnes(): void
    {
        $render = new Response()
            ->withStatus(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Language', 'de')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withAddedHeader('Link', '<https://example.test/a>; rel="preload"')
            ->withAddedHeader('Link', '<https://example.test/b>; rel="preload"')
            ->withHeader('Content-Security-Policy', "default-src 'self'")
            ->withHeader('Content-Length', '12')
            ->withHeader('Connection', 'keep-alive')
            ->withHeader('Cache-Control', 'public, max-age=600')
            ->withBody(new StreamFactory()->createStream('<html>result</html>'));

        $stored = CachedResponse::fromCacheEntry(CachedResponse::fromResponse($render)->toCacheEntry());
        self::assertNotNull($stored);
        $hit = $stored->toResponse(new ResponseFactory(), new StreamFactory());

        self::assertSame(200, $hit->getStatusCode());
        self::assertSame('<html>result</html>', (string)$hit->getBody());
        self::assertSame(Protocol::CACHE_HIT, $hit->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('de', $hit->getHeaderLine('Content-Language'));
        self::assertSame('DENY', $hit->getHeaderLine('X-Frame-Options'));
        self::assertSame(['<https://example.test/a>; rel="preload"', '<https://example.test/b>; rel="preload"'], $hit->getHeader('Link'));
        self::assertFalse($hit->hasHeader('Content-Security-Policy'), 'the core adds a fresh CSP header to the hit');
        self::assertFalse($hit->hasHeader('Content-Length'));
        self::assertFalse($hit->hasHeader('Connection'));
        self::assertSame('private, no-store', $hit->getHeaderLine('Cache-Control'), 'the body embeds a token');
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedEntries(): array
    {
        return [
            'false (cache miss)' => [false],
            'not an array' => ['<html></html>'],
            'no body' => [['headers' => []]],
            'body not a string' => [['body' => 1, 'headers' => []]],
            'headers not an array' => [['body' => '', 'headers' => 'x']],
        ];
    }

    #[Test]
    #[DataProvider('malformedEntries')]
    public function anythingButAWellFormedEntryReadsAsNoEntry(mixed $entry): void
    {
        self::assertNull(CachedResponse::fromCacheEntry($entry));
    }

    #[Test]
    public function headerValuesThatAreNotListsOfStringsAreSkipped(): void
    {
        $stored = CachedResponse::fromCacheEntry(['body' => 'b', 'headers' => ['X-A' => 'flat', 'X-B' => [1, 'kept'], 3 => ['x']]]);

        self::assertNotNull($stored);
        self::assertSame(['X-B' => ['kept']], $stored->headers);
    }
}
