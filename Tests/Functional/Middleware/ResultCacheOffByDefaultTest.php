<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Middleware;

use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Tests\Functional\Support\SolrSite;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * With the default configuration the result cache is off: a state POST for a genuine results
 * plugin carries no `X-Latch-Cache` header and leaves the cache table empty.
 */
final class ResultCacheOffByDefaultTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'reports', 'scheduler', 'tstemplate'];

    protected array $testExtensionsToLoad = [
        'apache-solr-for-typo3/solr',
        'f7media/solr-stateful-search',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => ['encryptionKey' => SolrSite::ENCRYPTION_KEY],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/pages.csv');
        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 12,
            'pid' => 2,
            'CType' => 'solr_pi_results',
            'colPos' => 0,
            'header' => 'Search',
        ]);
        $this->setUpFrontendRootPage(1, ['EXT:solr_stateful_search/Tests/Functional/Middleware/Fixtures/page.typoscript']);

        $path = $this->instancePath . '/typo3conf/sites/main';
        GeneralUtility::mkdir_deep($path);
        GeneralUtility::writeFile($path . '/config.yaml', Yaml::dump([
            'rootPageId' => 1,
            'base' => 'https://website.local/',
            'languages' => [['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/']],
        ], 99, 2));
    }

    #[Test]
    public function aStatePostIsNeitherMarkedNorStored(): void
    {
        $first = $this->post('/search', 12);
        $second = $this->post('/search', 12);

        self::assertSame(200, $first->getStatusCode());
        self::assertStringContainsString('<h1>Search</h1>', (string)$second->getBody());
        self::assertSame('', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('', $second->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame(0, $this->cacheEntries());
    }

    private function post(string $path, int $pluginId): ResponseInterface
    {
        $body = [
            Protocol::PLUGIN_FIELD => (string)$pluginId,
            Protocol::NAMESPACE => ['filter' => ['type:book']],
        ];
        // Written ourselves: the framework's own serialisation cannot encode nested arrays.
        $stream = new Stream('php://temp', 'rw');
        $stream->write(http_build_query($body));

        $request = new InternalRequest('https://website.local' . $path)
            ->withMethod('POST')
            ->withHeader('Origin', 'https://website.local')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($stream)
            ->withParsedBody($body);

        return $this->executeFrontendSubRequest($request);
    }

    private function cacheEntries(): int
    {
        return (int)$this->getConnectionPool()
            ->getConnectionForTable('cache_solr_stateful_search_results')
            ->count('*', 'cache_solr_stateful_search_results', []);
    }
}
