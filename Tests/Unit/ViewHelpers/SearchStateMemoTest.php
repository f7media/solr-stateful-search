<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\ViewHelpers;

use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\SearchResultSet;
use F7Media\SolrStatefulSearch\ViewHelpers\SearchStateMemo;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The memo keys a result set by identity, not by `spl_object_id()`. PHP hands an object id out again
 * once the object is freed, so an id-keyed memo can give a second results plugin on the page the
 * first plugin's token and state. These tests fail against any id-based keying: a second object is
 * a miss, and a freed object leaves nothing a recycled id could inherit.
 */
final class SearchStateMemoTest extends TestCase
{
    #[Test]
    public function distinctResultSetsNeverShareAnEntry(): void
    {
        $memo = new SearchStateMemo();
        $first = new SearchResultSet();
        $second = new SearchResultSet();

        $memo->set($first, ['pluginId' => 1]);

        self::assertSame(['pluginId' => 1], $memo->get($first));
        self::assertNull($memo->get($second));
    }

    #[Test]
    public function aFreedResultSetReleasesItsEntry(): void
    {
        $memo = new SearchStateMemo();
        $resultSet = new SearchResultSet();
        $memo->set($resultSet, ['pluginId' => 1]);
        self::assertSame(1, $memo->count());

        unset($resultSet);
        gc_collect_cycles();

        self::assertSame(0, $memo->count());
    }
}
