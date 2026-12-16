<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use ApacheSolrForTypo3\Solr\System\Configuration\TypoScriptConfiguration;
use ApacheSolrForTypo3\Solr\System\Solr\SolrConnection;

/**
 * Everything a query needs to answer for the same documents the vendor search would: the plugin's
 * configuration (TypoScript plus FlexForm), the page whose `allowedSites` apply, the visitor's
 * frontend groups, and the connection for the site and language.
 *
 * @internal
 */
final readonly class SearchScope
{
    /**
     * @param list<int> $frontendUserGroupIds
     */
    public function __construct(
        public TypoScriptConfiguration $configuration,
        public int $pageId,
        public array $frontendUserGroupIds,
        public SolrConnection $connection,
    ) {
    }
}
