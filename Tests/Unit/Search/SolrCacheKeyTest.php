<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Search;

use ApacheSolrForTypo3\Solr\System\Solr\SolrConnection;
use F7Media\SolrStatefulSearch\Search\SolrCacheKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Solarium\Core\Client\Endpoint;
use Solarium\QueryType\Select\Query\Query;

/**
 * Two answers that can differ never share a cache key: another core (EXT:solr's per-language
 * cores), another filter, another field of a stats query.
 */
final class SolrCacheKeyTest extends TestCase
{
    #[Test]
    public function theSameQueryOnTheSameCoreHasOneKey(): void
    {
        self::assertSame(
            SolrCacheKey::for($this->query(), $this->connection('core_de'), 's'),
            SolrCacheKey::for($this->query(), $this->connection('core_de'), 's'),
        );
    }

    #[Test]
    public function theSameQueryOnAnotherCoreHasAnotherKey(): void
    {
        self::assertNotSame(
            SolrCacheKey::for($this->query(), $this->connection('core_de'), 's'),
            SolrCacheKey::for($this->query(), $this->connection('core_en'), 's'),
        );
    }

    #[Test]
    public function anotherFilterHasAnotherKey(): void
    {
        self::assertNotSame(
            SolrCacheKey::for($this->query('{!typo3access}-1,0'), $this->connection('core_de'), 's'),
            SolrCacheKey::for($this->query('{!typo3access}-1,0,7'), $this->connection('core_de'), 's'),
        );
    }

    #[Test]
    public function theDiscriminatorAndThePrefixAreParts(): void
    {
        $connection = $this->connection('core_de');

        self::assertNotSame(SolrCacheKey::for($this->query(), $connection, 'b', 'year_intS'), SolrCacheKey::for($this->query(), $connection, 'b', 'pages_intS'));
        self::assertNotSame(SolrCacheKey::for($this->query(), $connection, 'b'), SolrCacheKey::for($this->query(), $connection, 's'));
    }

    private function query(string $access = '{!typo3access}-1,0'): Query
    {
        $query = new Query();
        $query->setQuery('*:*');
        $query->createFilterQuery('siteHash')->setQuery('siteHash:"abc"');
        $query->createFilterQuery('access')->setQuery($access);

        return $query;
    }

    private function connection(string $core): SolrConnection
    {
        $connection = $this->createMock(SolrConnection::class);
        $connection->method('getEndpoint')->willReturn(new Endpoint(['scheme' => 'http', 'host' => 'solr', 'port' => 8983, 'path' => '/', 'core' => $core]));

        return $connection;
    }
}
