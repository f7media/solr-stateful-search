<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The JSON answers of the endpoint actions. Always `no-store`: suggestions embed tokens, a minted
 * permalink is one visitor's, and an error is one request's.
 *
 * @internal
 */
final class JsonResponse
{
    /**
     * @param array<string, mixed> $data
     */
    public static function create(
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
        array $data,
        int $status = 200,
    ): ResponseInterface {
        return $responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($streamFactory->createStream(
                json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ));
    }

    /**
     * `{"error": "<code>"}`, the code one of the `Protocol::ERROR_*` values.
     */
    public static function error(
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface $streamFactory,
        int $status,
        string $code,
    ): ResponseInterface {
        return self::create($responseFactory, $streamFactory, ['error' => $code], $status);
    }
}
