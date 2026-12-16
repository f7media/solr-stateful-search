<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Search;

use ApacheSolrForTypo3\Solr\ConnectionManager;
use ApacheSolrForTypo3\Solr\Domain\Search\Query\Query;
use ApacheSolrForTypo3\Solr\Domain\Site\SiteHashService;
use ApacheSolrForTypo3\Solr\System\Solr\Document\Document;
use ApacheSolrForTypo3\Solr\System\Solr\SolrConnection;
use F7Media\SolrStatefulSearch\Tests\Functional\Support\SolrSite;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Two sites on one live Solr core, with probe documents per leak vector:
 *
 *   zyxpublic      site alpha, public, type latch_spike     → the only admissible term on alpha
 *   zyxrestricted  site alpha, fe_group 7                 → leaks without the access filter
 *   zyxfiltered    site alpha, public, type latch_other     → leaks without the TypoScript filter
 *   zyxsecondsite  site beta, public                      → leaks without the siteHash filter
 *
 * The same documents carry distinct values in `latchspike_year_intS` for the stats probes. Every term
 * and field is unique to these tests, so they tolerate other data on the core (the dev instance
 * shares it) without filtering on anything the production queries would not filter on.
 * Subclasses add documents through {@see additionalDocuments()}.
 *
 * Requires Solr: host from `TYPO3_SOLR_HOST` (default `solr`), core from `LATCH_SOLR_CORE`
 * (default `core_en`). An unreachable Solr fails the test rather than skipping it, because a
 * skipped security test reads as a green gate.
 */
abstract class AbstractSolrFixtureTestCase extends FunctionalTestCase
{
    protected const string FIELD_YEAR = 'latchspike_year_intS';

    protected const int RESTRICTED_GROUP = 7;

    /** Search page of site alpha (root 1) and of site beta (root 10). */
    protected const int ALPHA_PAGE = 2;

    protected const int BETA_PAGE = 11;

    /**
     * EXT:solr 14 depends on these core extensions; the testing framework loads only what is
     * listed, so the list mirrors its `require`.
     */
    protected array $coreExtensionsToLoad = [
        'backend',
        'reports',
        'scheduler',
        'tstemplate',
    ];

    protected array $testExtensionsToLoad = [
        'apache-solr-for-typo3/solr',
        'f7media/solr-stateful-search',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => ['encryptionKey' => SolrSite::ENCRYPTION_KEY],
    ];

    protected SolrConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/pages.csv');
        $this->writeSite('alpha', 1, 'https://alpha.example/');
        $this->writeSite('beta', 10, 'https://beta.example/');
        $this->get(CacheManager::class)->flushCaches();

        $this->connection = $this->get(ConnectionManager::class)->getConnectionByRootPageId(1);
        $this->indexFixtureDocuments();
    }

    protected function tearDown(): void
    {
        $this->removeFixtureDocuments();
        parent::tearDown();
    }

    /**
     * @return list<Document>
     */
    protected function additionalDocuments(string $alphaSiteHash, string $betaSiteHash): array
    {
        return [];
    }

    /**
     * The TypoScript setup a search page would carry: EXT:solr's default `allowedSites` (the
     * current site only), and a TypoScript filter restricting the search to one type — the shape a
     * FlexForm restriction takes once overlaid.
     *
     * @return array<string, mixed>
     */
    protected function setupArray(): array
    {
        return [
            'plugin.' => [
                'tx_solr.' => [
                    'search.' => [
                        'query.' => [
                            'allowedSites' => '__solr_current_site',
                            'filter.' => [
                                'onlySpike' => 'type:latch_spike',
                            ],
                        ],
                    ],
                    'suggest.' => [
                        'suggestField' => 'spell',
                        'numberOfSuggestions' => '10',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    protected function facetTerms(Query $query, string $field): array
    {
        $decoded = json_decode((string)$this->connection->getReadService()->search($query)->getRawResponse(), true);
        $raw = is_array($decoded) ? ($decoded['facet_counts']['facet_fields'][$field] ?? []) : [];

        $terms = [];
        foreach (array_is_list($raw) ? array_chunk($raw, 2) : array_map(null, array_keys($raw), $raw) as [$term, $count]) {
            if (is_string($term) && str_starts_with($term, 'zyx') && (int)$count > 0) {
                $terms[] = $term;
            }
        }
        sort($terms);

        return $terms;
    }

    /**
     * @return array{min: float, max: float}
     */
    protected function stats(Query $query): array
    {
        $decoded = json_decode((string)$this->connection->getReadService()->search($query)->getRawResponse(), true);
        $fieldStats = is_array($decoded) ? ($decoded['stats']['stats_fields'][self::FIELD_YEAR] ?? []) : [];

        return ['min' => (float)($fieldStats['min'] ?? 0), 'max' => (float)($fieldStats['max'] ?? 0)];
    }

    protected function document(string $id, string $type, string $siteHash, string $access, string $word, int $year): Document
    {
        $document = new Document();
        $document->setField('id', 'latch-spike/' . $id);
        $document->setField('appKey', 'EXT:solr');
        $document->setField('type', $type);
        $document->setField('siteHash', $siteHash);
        $document->setField('access', $access);
        $document->setField('title', $word);
        $document->setField('content', $word);
        $document->setField(self::FIELD_YEAR, $year);

        return $document;
    }

    private function indexFixtureDocuments(): void
    {
        $this->removeFixtureDocuments();

        $siteHashService = $this->get(SiteHashService::class);
        $alpha = $siteHashService->getSiteHashForSiteIdentifier('alpha');
        $beta = $siteHashService->getSiteHashForSiteIdentifier('beta');

        $documents = [
            $this->document('public-1', 'latch_spike', $alpha, 'r:0', 'zyxpublic', 1950),
            $this->document('public-2', 'latch_spike', $alpha, 'r:0', 'zyxpublic', 1990),
            $this->document('restricted', 'latch_spike', $alpha, 'r:' . self::RESTRICTED_GROUP, 'zyxrestricted', 1066),
            $this->document('filtered', 'latch_other', $alpha, 'r:0', 'zyxfiltered', 3500),
            $this->document('second-site', 'latch_spike', $beta, 'r:0', 'zyxsecondsite', 2999),
            ...$this->additionalDocuments($alpha, $beta),
        ];

        $response = $this->connection->getWriteService()->addDocuments($documents);
        self::assertSame(200, $response->getHttpStatus(), 'Indexing the fixture failed: ' . $response->getRawResponse());
        $this->connection->getWriteService()->commit();
    }

    private function removeFixtureDocuments(): void
    {
        $this->connection->getWriteService()->deleteByQuery('type:(latch_spike OR latch_other)');
        $this->connection->getWriteService()->commit();
    }

    private function writeSite(string $identifier, int $rootPageId, string $base): void
    {
        $configuration = SolrSite::configuration($rootPageId, $base);

        $path = $this->instancePath . '/typo3conf/sites/' . $identifier;
        GeneralUtility::mkdir_deep($path);
        GeneralUtility::writeFile($path . '/config.yaml', Yaml::dump($configuration, 99, 2));
    }
}
