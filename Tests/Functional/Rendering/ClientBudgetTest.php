<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;

/**
 * `settings.clientBudget` through the real frontend: the third state POST of one public address
 * within the interval is answered 429, while the framework's loopback address is never limited.
 */
final class ClientBudgetTest extends AbstractSearchPageTestCase
{
    protected function extraConstants(): string
    {
        return "plugin.tx_solrstatefulsearch.settings.clientBudget.enabled = 1\nplugin.tx_solrstatefulsearch.settings.clientBudget.limit = 2\n";
    }

    #[Test]
    public function theThirdPostOfAPublicAddressGets429(): void
    {
        self::assertSame(200, $this->post('203.0.113.7')->getStatusCode());
        self::assertSame(200, $this->post('203.0.113.7')->getStatusCode());

        $third = $this->post('203.0.113.7');

        self::assertSame(429, $third->getStatusCode());
        self::assertGreaterThanOrEqual(1, (int)$third->getHeaderLine('Retry-After'));
        self::assertSame(200, $this->post('203.0.113.8')->getStatusCode(), 'another address has its own budget');
    }

    #[Test]
    public function aLoopbackAddressIsNeverLimited(): void
    {
        for ($i = 1; $i <= 4; ++$i) {
            self::assertSame(200, $this->post('127.0.0.1')->getStatusCode(), 'request ' . $i);
        }
    }

    private function post(string $address): ResponseInterface
    {
        $stream = new Stream('php://temp', 'rw');
        $stream->write(http_build_query(['tx_solr' => ['filter' => ['language:fr']], 'latch_plugin' => '1']));

        return $this->executeFrontendSubRequest(
            new InternalRequest('https://roundtrip.example/search')
                ->withMethod('POST')
                ->withServerParams([
                    'SCRIPT_NAME' => '/index.php',
                    'HTTP_HOST' => 'roundtrip.example',
                    'SERVER_NAME' => 'roundtrip.example',
                    'HTTPS' => 'on',
                    'REMOTE_ADDR' => $address,
                ])
                ->withHeader('Origin', 'https://roundtrip.example')
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withBody($stream),
        );
    }
}
