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
 * The result cache against the real frontend middleware stack: what the key separates.
 *
 * The key is built from routing facts (site, page, language, routed arguments) and the posted
 * plugin id, so a state posted to one page must never be served on another.
 *
 * No Solr involved: the pages render plain TypoScript, which is all the cache needs to store.
 */
final class ResultCacheBindingTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'reports', 'scheduler', 'tstemplate'];

    protected array $testExtensionsToLoad = [
        'apache-solr-for-typo3/solr',
        'f7media/solr-stateful-search',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => ['encryptionKey' => SolrSite::ENCRYPTION_KEY],
        // The result cache is off by default; these tests are about what it keys on.
        'EXTENSIONS' => ['solr_stateful_search' => ['resultCacheLifetime' => '300']],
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
    public function pluginFieldPostPopulatesAndHitsTheCache(): void
    {
        $first = $this->post('/search', 12);
        $second = $this->post('/search', 12);

        self::assertSame('miss', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('hit', $second->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertStringContainsString('<h1>Search</h1>', (string)$second->getBody());
        self::assertSame(1, $this->cacheEntries());
    }

    /**
     * The render depends on every routed argument, not only `tx_solr`. A
     * cHash-excluded parameter reaches the page (and whatever plugin reads it), so the same state
     * posted with it must not be answered from, or stored as, the plain page's entry.
     */
    #[Test]
    public function otherRoutedArgumentsSeparateCacheEntries(): void
    {
        $plain = $this->post('/search', 12);
        $variant = $this->post('/search?utm_source=poisoned', 12);
        $plainAgain = $this->post('/search', 12);

        self::assertSame('miss', $plain->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('miss', $variant->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('hit', $plainAgain->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame(2, $this->cacheEntries());
    }

    #[Test]
    public function aPluginOfAnotherPageIsNotCachedOnThisPage(): void
    {
        $search = $this->post('/search', 12);
        $other = $this->post('/other', 12);

        self::assertSame('miss', $search->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('', $other->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertStringContainsString('<h1>Other</h1>', (string)$other->getBody());
        self::assertSame(1, $this->cacheEntries());
    }

    #[Test]
    public function aMadeUpPluginIdIsNotCached(): void
    {
        $forged = $this->post('/search', 99999);
        $genuine = $this->post('/search', 12);
        $genuineAgain = $this->post('/search', 12);

        self::assertSame('', $forged->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('miss', $genuine->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('hit', $genuineAgain->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame(1, $this->cacheEntries());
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
