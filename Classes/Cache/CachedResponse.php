<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Cache;

use F7Media\SolrStatefulSearch\Http\Protocol;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * A rendered search response as the result cache stores it: the body and the headers worth
 * replaying.
 *
 * Every header the render set — `config.additionalHeaders`, security headers, `Content-Language`,
 * `Link` — is replayed on a hit, so a hit answers with the same header set as a miss. Never stored
 * ({@see UNSTORED_HEADERS}):
 *
 *  - the hop-by-hop headers, which belong to one connection;
 *  - `Set-Cookie`, though a response carrying one is never stored anyway;
 *  - `Content-Security-Policy` and its report-only twin: the core's CSP middleware leaves a
 *    response alone when it already carries one, and a hit must get a fresh header for its own
 *    request rather than replay the nonce-free policy of the render;
 *  - `Content-Length`, recomputed for the body that is sent;
 *  - `Cache-Control`: a hit sets `private, no-store` itself, because it answers a POST and no
 *    shared cache downstream may keep it.
 *
 * @internal
 */
final readonly class CachedResponse
{
    /** Lowercase. */
    public const array UNSTORED_HEADERS = [
        'connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'te', 'trailer', 'transfer-encoding', 'upgrade',
        'set-cookie',
        'content-security-policy', 'content-security-policy-report-only',
        'content-length',
        'cache-control',
    ];

    /**
     * @param array<string, list<string>> $headers
     */
    private function __construct(
        public string $body,
        public array $headers,
    ) {
    }

    /**
     * Reads the body once. The caller hands the rest of the stack a fresh stream with
     * {@see withFreshBody()}: the original may not be seekable, so it cannot be rewound.
     */
    public static function fromResponse(ResponseInterface $response): self
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            if (!self::isUnstored($name)) {
                $headers[$name] = array_values($values);
            }
        }

        return new self((string)$response->getBody(), $headers);
    }

    /**
     * The entry as read back from the cache; null for anything that is not a well-formed entry.
     */
    public static function fromCacheEntry(mixed $entry): ?self
    {
        if (!is_array($entry) || !is_string($entry['body'] ?? null) || !is_array($entry['headers'] ?? null)) {
            return null;
        }

        $headers = [];
        foreach ($entry['headers'] as $name => $values) {
            if (!is_string($name) || !is_array($values) || self::isUnstored($name)) {
                continue;
            }
            $values = array_values(array_filter($values, 'is_string'));
            if ($values !== []) {
                $headers[$name] = $values;
            }
        }

        return new self($entry['body'], $headers);
    }

    /**
     * @return array{body: string, headers: array<string, list<string>>}
     */
    public function toCacheEntry(): array
    {
        return ['body' => $this->body, 'headers' => $this->headers];
    }

    /**
     * The response for a cache hit, built from the factories: delegating to the request handler
     * and swapping the body would run the Solr query and the render first, which is precisely the
     * work the cache exists to avoid.
     */
    public function toResponse(ResponseFactoryInterface $responseFactory, StreamFactoryInterface $streamFactory): ResponseInterface
    {
        $response = $responseFactory->createResponse(200)->withHeader('Content-Type', 'text/html; charset=utf-8');

        foreach ($this->headers as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        return $response
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader(Protocol::HEADER_CACHE, Protocol::CACHE_HIT)
            ->withBody($streamFactory->createStream($this->body));
    }

    public function withFreshBody(ResponseInterface $response, StreamFactoryInterface $streamFactory): ResponseInterface
    {
        return $response->withBody($streamFactory->createStream($this->body));
    }

    private static function isUnstored(string $name): bool
    {
        return in_array(strtolower($name), self::UNSTORED_HEADERS, true);
    }
}
