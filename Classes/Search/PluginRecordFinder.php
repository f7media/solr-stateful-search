<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Finds the EXT:solr results plugin on a page.
 *
 * @internal Not final only because tests replace it with a double.
 */
readonly class PluginRecordFinder
{
    public const string PLUGIN_CTYPE = 'solr_pi_results';

    public function __construct(
        private ConnectionPool $connectionPool,
    ) {
    }

    /**
     * The tt_content uid of the first visible results plugin on $pageId, 0 when there is none.
     *
     * Content elements of a translated page live on the default-language page record, so a
     * translated page uid finds nothing; it resolves through `l10n_parent`. The default-language
     * element is also the one whose `pi_flexform` scopes the search.
     */
    public function findOnPage(int $pageId): int
    {
        $uid = $this->findOnPageRecord($pageId);

        if ($uid !== 0) {
            return $uid;
        }

        $parent = $this->defaultLanguagePage($pageId);

        return $parent > 0 ? $this->findOnPageRecord($parent) : 0;
    }

    /**
     * $pluginId when it is a visible results plugin on $pageId (or on its default-language page),
     * 0 otherwise. A plugin id from a form is client input: without this check it would select the
     * FlexForm, and with it the search scope, of any content element.
     */
    public function verifiedOnPage(int $pluginId, int $pageId): int
    {
        if ($pluginId <= 0 || $pageId <= 0) {
            return 0;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $queryBuilder->getRestrictions()->removeAll();

        $pid = $queryBuilder
            ->select('pid')
            ->from('tt_content')
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($pluginId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('hidden', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('CType', $queryBuilder->createNamedParameter(self::PLUGIN_CTYPE)),
            )
            ->executeQuery()
            ->fetchOne();

        if (!is_numeric($pid)) {
            return 0;
        }

        return (int)$pid === $pageId || (int)$pid === $this->defaultLanguagePage($pageId) ? $pluginId : 0;
    }

    private function defaultLanguagePage(int $pageId): int
    {
        $pages = $this->connectionPool->getQueryBuilderForTable('pages');
        $pages->getRestrictions()->removeAll();

        $parent = $pages
            ->select('l10n_parent')
            ->from('pages')
            ->where($pages->expr()->eq('uid', $pages->createNamedParameter($pageId, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();

        return is_numeric($parent) ? (int)$parent : 0;
    }

    private function findOnPageRecord(int $pageId): int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $queryBuilder->getRestrictions()->removeAll();

        $uid = $queryBuilder
            ->select('uid')
            ->from('tt_content')
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pageId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('hidden', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('CType', $queryBuilder->createNamedParameter(self::PLUGIN_CTYPE)),
            )
            ->orderBy('sorting')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        return is_numeric($uid) ? (int)$uid : 0;
    }
}
