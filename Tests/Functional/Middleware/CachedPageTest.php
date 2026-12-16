<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Middleware;

use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Tests\Functional\Support\SolrSite;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * A content page the page cache serves without a USER_INT carries no computed TypoScript setup
 *. Requests that make the middlewares look at their settings — a stray
 * `?tx_solr[q]=` link, a state POST, an endpoint action — must not turn that into a 500 on every
 * ordinary page of the site.
 *
 * The testing framework replaces the page cache with a NullBackend; this test restores the
 * database backend, because only a page served from cache reproduces the condition.
 */
final class CachedPageTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'reports', 'scheduler', 'tstemplate'];

    protected array $testExtensionsToLoad = [
        'apache-solr-for-typo3/solr',
        'f7media/solr-stateful-search',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => [
            'encryptionKey' => SolrSite::ENCRYPTION_KEY,
            'caching' => ['cacheConfigurations' => ['pages' => ['backend' => Typo3DatabaseBackend::class]]],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/pages.csv');
        $this->setUpFrontendRootPage(1, ['EXT:solr_stateful_search/Tests/Functional/Middleware/Fixtures/page.typoscript']);

        $path = $this->instancePath . '/typo3conf/sites/main';
        GeneralUtility::mkdir_deep($path);
        GeneralUtility::writeFile($path . '/config.yaml', Yaml::dump([
            'rootPageId' => 1,
            'base' => 'https://website.local/',
            'languages' => [['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/']],
        ], 99, 2));

        // Render once, then serve from cache: the second answer is the one without TypoScript setup.
        self::assertSame(200, $this->fetch('/other')->getStatusCode());
        self::assertSame(200, $this->fetch('/other')->getStatusCode());
    }

    #[Test]
    public function legacyQueryArgumentOnACachedContentPageRendersThePage(): void
    {
        $response = $this->fetch('/other?tx_solr%5Bq%5D=x');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h1>Other</h1>', (string)$response->getBody());
    }

    #[Test]
    public function legacyFilterArgumentOnACachedContentPageRendersThePage(): void
    {
        $response = $this->fetch('/other?tx_solr%5Bfilter%5D%5B%5D=language%3Ade');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h1>Other</h1>', (string)$response->getBody());
    }

    #[Test]
    public function statePostToACachedContentPageRendersThePage(): void
    {
        $response = $this->post('/other', [Protocol::PLUGIN_FIELD => '1', Protocol::NAMESPACE => ['q' => 'x']]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<h1>Other</h1>', (string)$response->getBody());
        self::assertSame('', $response->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function endpointActionOnACachedContentPageIsRefusedAsNotASearchPage(): void
    {
        $response = $this->post('/other', ['q' => 'sha'], [
            Protocol::ACTION_HEADER => Protocol::ACTION_SUGGEST,
            'Sec-Fetch-Site' => 'same-origin',
        ]);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'not-a-search-page'], json_decode((string)$response->getBody(), true));
    }

    private function fetch(string $path): ResponseInterface
    {
        return $this->executeFrontendSubRequest(new InternalRequest('https://website.local' . $path));
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function post(string $path, array $body, array $headers = []): ResponseInterface
    {
        $stream = new Stream('php://temp', 'rw');
        $stream->write(http_build_query($body));

        $request = new InternalRequest('https://website.local' . $path)
            ->withMethod('POST')
            ->withHeader('Origin', 'https://website.local')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($stream)
            ->withParsedBody($body);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->executeFrontendSubRequest($request);
    }
}
