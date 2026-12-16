<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;

/**
 * A state POST needs nothing from a previous page view: no token, no session, no cookie.
 */
final class PlainPostTest extends AbstractSearchPageTestCase
{
    #[Test]
    public function aPostOfFilterAndPluginIdWithoutFetchingThePageFirstIsAnswered(): void
    {
        $body = http_build_query(['tx_solr' => ['filter' => ['language:fr']], 'latch_plugin' => '1']);
        $stream = new Stream('php://temp', 'rw');
        $stream->write($body);

        $response = $this->executeFrontendSubRequest(
            new InternalRequest('https://roundtrip.example/search')
                ->withMethod('POST')
                ->withHeader('Origin', 'https://roundtrip.example')
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withBody($stream),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(4, $this->resultCount((string)$response->getBody()));
        self::assertStringContainsString('data-latch-remove="language:fr"', (string)$response->getBody());
    }
}
