<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use ApacheSolrForTypo3\Solr\ConnectionManager;
use ApacheSolrForTypo3\Solr\Domain\Site\SiteHashService;
use ApacheSolrForTypo3\Solr\System\Solr\Document\Document;
use ApacheSolrForTypo3\Solr\System\Solr\SolrConnection;
use F7Media\SolrStatefulSearch\Tests\Functional\Rendering\Support\FormSubmitter;
use F7Media\SolrStatefulSearch\Tests\Functional\Support\SolrSite;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * A search page rendered by the real frontend: EXT:solr's results plugin, the dev fixture's site
 * set (the same facet configuration as the dev instance), this extension's rendering and guard
 * switched on, and twelve documents indexed with known values, so every expected count is exact.
 * Subclasses add constants through {@see extraConstants()}.
 *
 * Requires Solr: host from `TYPO3_SOLR_HOST` (default `solr`), core from `LATCH_SOLR_CORE`
 * (default `core_en`). Documents are scoped to this test's site hash and removed afterwards.
 */
abstract class AbstractSearchPageTestCase extends FunctionalTestCase
{
    protected const string SITE = 'roundtrip';

    protected array $coreExtensionsToLoad = ['backend', 'reports', 'scheduler', 'tstemplate', 'fluid_styled_content'];

    protected array $testExtensionsToLoad = [
        'apache-solr-for-typo3/solr',
        'f7media/solr-stateful-search',
        'f7media/latch-fixture',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => ['encryptionKey' => SolrSite::ENCRYPTION_KEY],
    ];

    protected SolrConnection $connection;

    protected string $siteHash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/pages.csv');
        $this->writeSite();
        $this->get(CacheManager::class)->flushCaches();

        $this->connection = $this->get(ConnectionManager::class)->getConnectionByRootPageId(1);
        $this->siteHash = $this->get(SiteHashService::class)->getSiteHashForSiteIdentifier(self::SITE);
        $this->indexDocuments();
    }

    protected function tearDown(): void
    {
        $this->connection->getWriteService()->deleteByQuery('siteHash:"' . $this->siteHash . '"');
        $this->connection->getWriteService()->commit();
        parent::tearDown();
    }

    /**
     * TypoScript constants added to the site, one per line.
     */
    protected function extraConstants(): string
    {
        return '';
    }

    /**
     * TypoScript setup added to the site, one line per statement.
     */
    protected function extraSetup(): string
    {
        return '';
    }

    protected function getPage(string $path): ResponseInterface
    {
        return $this->executeFrontendSubRequest(new InternalRequest('https://roundtrip.example' . $path));
    }

    /**
     * Posts a form of $html as a browser without JavaScript would and returns the raw response
     * (redirects are not followed).
     *
     * @param list<string> $toggle
     * @param array<string, string> $fill
     * @param array<string, string> $headers
     */
    protected function postForm(string $html, string $formSelector, array $toggle = [], array $fill = [], ?string $press = null, array $headers = []): ResponseInterface
    {
        $submitter = new FormSubmitter($html);
        $body = FormSubmitter::encode($submitter->body($submitter->form($formSelector), $toggle, $fill, $press));

        $stream = new Stream('php://temp', 'rw');
        $stream->write($body);

        $request = new InternalRequest('https://roundtrip.example/search')
            ->withMethod('POST')
            ->withHeader('Origin', 'https://roundtrip.example')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($stream);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->executeFrontendSubRequest($request);
    }

    /**
     * Posts a form like {@see postForm()} and returns the page it answers with, asserting a 200.
     *
     * @param list<string> $toggle
     * @param array<string, string> $fill
     */
    protected function submit(string $html, string $formSelector, array $toggle = [], array $fill = [], ?string $press = null): string
    {
        $response = $this->postForm($html, $formSelector, $toggle, $fill, $press);
        self::assertSame(200, $response->getStatusCode(), 'POST of ' . $formSelector . ' answered ' . $response->getStatusCode());

        return (string)$response->getBody();
    }

    protected function html(ResponseInterface $response): string
    {
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    protected function resultCount(string $html): int
    {
        if (preg_match('/Found (\d+) results?/', $html, $match) === 1) {
            return (int)$match[1];
        }
        if (str_contains($html, 'Found 1 result')) {
            return 1;
        }

        return str_contains($html, 'result-none') ? 0 : -1;
    }

    /**
     * @return list<string>
     */
    protected function titles(string $html): array
    {
        preg_match_all('/<h3 class="results-topic"><a[^>]*>([^<]+)<\/a>/', $html, $matches);

        return $matches[1];
    }

    /**
     * Twelve books: 8 English, 4 French; LoCC P (5) or Q (7); issued 1975–2021; authors with known
     * birth years. Every count asserted above follows from this table.
     */
    protected function indexDocuments(): void
    {
        $rows = [
            // title, language, author, birth year, issued, LoCC class/subclass
            ['Alpha fr', 'fr', 'Verne, Jules', 1828, 1975, 'P', 'PQ'],
            ['Bravo', 'en', 'Austen, Jane', 1775, 1985, 'P', 'PR'],
            ['Charlie', 'en', 'Austen, Jane', 1775, 1991, 'P', 'PR'],
            ['Delta fr', 'fr', 'Verne, Jules', 1828, 1994, 'Q', 'QA'],
            ['Echo', 'en', 'Twain, Mark', 1835, 1998, 'P', 'PS'],
            ['Foxtrot', 'en', 'Twain, Mark', 1835, 2001, 'Q', 'QB'],
            ['Golf', 'en', 'Wells, H. G.', 1866, 2003, 'Q', 'QC'],
            ['Hotel', 'en', 'Wells, H. G.', 1866, 2006, 'Q', 'QA'],
            ['India', 'en', 'Doyle, Arthur Conan', 1859, 2009, 'Q', 'QB'],
            ['Juliett', 'en', 'Doyle, Arthur Conan', 1859, 2012, 'P', 'PR'],
            ['Kilo fr', 'fr', 'Verne, Jules', 1828, 2015, 'Q', 'QC'],
            ['Lima fr', 'fr', 'Hugo, Victor', 1802, 2021, 'Q', 'QA'],
        ];

        $documents = [];
        foreach ($rows as $uid => [$title, $language, $author, $birthYear, $issued, $class, $subclass]) {
            $document = new Document();
            $document->setField('id', $this->siteHash . '/tx_latchfixture_book/' . ($uid + 1));
            $document->setField('appKey', 'EXT:solr');
            $document->setField('type', 'tx_latchfixture_book');
            $document->setField('siteHash', $this->siteHash);
            $document->setField('access', 'r:0');
            $document->setField('uid', $uid + 1);
            $document->setField('pid', 2);
            $document->setField('title', $title);
            $document->setField('content', $title . ' ' . $author);
            $document->setField('author', $author);
            $document->setField('type_stringS', 'Text');
            $document->setField('language_stringS', $language);
            $document->setField('issued_intS', $issued);
            $document->setField('issued_dateS', $issued . '-06-15T00:00:00Z');
            $document->setField('author_birth_year_intS', $birthYear);
            $document->setField('loccHierarchy_stringM', ['0-' . $class . '/', '1-' . $class . '/' . $subclass . '/']);
            $documents[] = $document;
        }

        $response = $this->connection->getWriteService()->addDocuments($documents);
        self::assertSame(200, $response->getHttpStatus(), 'Indexing failed: ' . $response->getRawResponse());
        $this->connection->getWriteService()->commit();
    }

    /**
     * Site configuration merged on top of the fixture site (e.g. `routeEnhancers`).
     *
     * @return array<string, mixed>
     */
    protected function extraSiteConfiguration(): array
    {
        return [];
    }

    protected function writeSite(): void
    {
        $path = $this->instancePath . '/typo3conf/sites/' . self::SITE;
        GeneralUtility::mkdir_deep($path);
        GeneralUtility::writeFile($path . '/config.yaml', Yaml::dump($this->extraSiteConfiguration() + [
            'dependencies' => ['typo3/fluid-styled-content', 'f7media/latch-fixture', 'f7media/solr-stateful-search'],
        ] + SolrSite::configuration(1, 'https://roundtrip.example/'), 99, 2));
        file_put_contents($path . '/setup.typoscript', file_get_contents(__DIR__ . '/Fixtures/setup.typoscript') . $this->extraSetup());
        file_put_contents($path . '/constants.typoscript', file_get_contents(__DIR__ . '/Fixtures/constants.typoscript') . $this->extraConstants());
    }
}
