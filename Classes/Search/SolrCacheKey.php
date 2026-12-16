<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use ApacheSolrForTypo3\Solr\System\Solr\SolrConnection;
use Solarium\QueryType\Select\Query\Query;

/**
 * The cache identity of a Solr query's answer: the core it is sent to, its main query, its filters
 * (site hash, access groups, TypoScript and FlexForm scope) and its parameters, plus whatever the
 * caller adds for parts the parameters do not show.
 *
 * The core matters because EXT:solr serves each language from a core of its own and adds no
 * language filter: the same query on the German and the English core is two different answers.
 * Solarium keeps components such as stats outside `getParams()`, so a caller using one names what
 * it asked for in `$discriminator`.
 *
 * @internal
 */
final class SolrCacheKey
{
    public static function for(Query $query, SolrConnection $connection, string $prefix, string $discriminator = ''): string
    {
        $filters = [];
        foreach ($query->getFilterQueries() as $key => $filterQuery) {
            $filters[(string)$key] = $filterQuery->getQuery();
        }
        ksort($filters);

        $params = $query->getParams();
        ksort($params);

        return $prefix . hash('sha256', json_encode(
            [self::core($connection), $query->getQuery(), $filters, $params, $discriminator],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    private static function core(SolrConnection $connection): string
    {
        try {
            return $connection->getEndpoint('read')->getCoreBaseUri();
        } catch (\Throwable) {
            // Without a core URI the answer cannot be told apart from another core's; the caller
            // still gets a key, scoped by everything else, and the query names the connection
            // object instead so two connections in one process never share it.
            return 'connection#' . spl_object_id($connection);
        }
    }
}
