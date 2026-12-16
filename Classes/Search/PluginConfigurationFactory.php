<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use ApacheSolrForTypo3\Solr\System\Configuration\TypoScriptConfiguration;
use ApacheSolrForTypo3\Solr\System\Service\ConfigurationService;
use F7Media\SolrStatefulSearch\Exception\ConfigurationException;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Builds the per-request EXT:solr configuration for one plugin instance, the way
 * EXT:solr's AbstractBaseController::initialize() does: global TypoScript first, then the
 * plugin instance's own FlexForm settings on top.
 *
 * Every query this extension sends to Solr on its own (suggest, field stats, the seam gate)
 * has to see the same configuration the vendor SearchController sees, or it answers for a
 * different search than the one on the page. Three facts about the vendor side are easy to
 * miss and expensive to get wrong:
 *
 *  - **The FlexForm overlay is mandatory.** Each plugin instance may carry its own
 *    restriction in `pi_flexform` (a filter scoping one page's search to one record type or
 *    one department, for instance). Skip the overlay and a query silently answers from the
 *    whole index.
 *  - **An absent `q` is not an empty `q`.** SearchResultSetService treats a missing `q` as
 *    an initial search, which the FlexForm can enable via `initializeWithEmptyQuery` /
 *    `showResultsOfInitialEmptyQuery`, but bails on an empty *string* unless
 *    `search.query.allowEmptyQuery` is on. Whoever builds a SearchRequest from this
 *    configuration must omit `q` when it is empty rather than pass `''`, or a page that
 *    renders results and facets gets zero of both.
 *  - **The plugin id comes from the verified token, never from the request body.** The id
 *    selects which FlexForm restriction applies; taking it from the body would let a client
 *    swap a scoped plugin's restriction for an unscoped one.
 *
 * @internal
 */
final readonly class PluginConfigurationFactory
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private ConfigurationService $configurationService,
    ) {
    }

    /**
     * @param int $pluginId tt_content uid of the plugin instance; 0 = no instance overlay.
     */
    public function forPlugin(ServerRequestInterface $request, int $pageId, int $pluginId): TypoScriptConfiguration
    {
        $frontendTypoScript = $request->getAttribute('frontend.typoscript');

        if (!$frontendTypoScript instanceof FrontendTypoScript) {
            throw new ConfigurationException(
                'Request carries no frontend.typoscript attribute. The caller must run '
                . 'after typo3/cms-frontend/prepare-tsfe-rendering.',
                1754200100,
            );
        }

        if (!$frontendTypoScript->hasSetup()) {
            throw new ConfigurationException(
                'Request carries no computed TypoScript setup: the page was served from the page cache '
                . 'without a USER_INT, so it has no results plugin whose configuration could be built.',
                1790300101,
            );
        }

        $configuration = GeneralUtility::makeInstance(
            TypoScriptConfiguration::class,
            $frontendTypoScript->getSetupArray(),
            $pageId,
        );

        return $this->withPluginFlexForm($configuration, $pluginId);
    }

    /**
     * Applies a plugin instance's FlexForm on top of a configuration built elsewhere — in CLI,
     * where there is no frontend request, from EXT:solr's own page configuration loader.
     */
    public function withPluginFlexForm(TypoScriptConfiguration $configuration, int $pluginId): TypoScriptConfiguration
    {
        $flexForm = $this->loadPluginFlexForm($pluginId);
        if ($flexForm !== '') {
            $this->configurationService->overrideConfigurationWithFlexFormSettings($flexForm, $configuration);
        }

        return $configuration;
    }

    /**
     * Returns the raw pi_flexform of the plugin instance, or '' when there is none.
     *
     * Restrictions are removed except `deleted`: a hidden or time-restricted plugin still
     * defines the scope its already-rendered tokens were minted for.
     */
    private function loadPluginFlexForm(int $pluginId): string
    {
        if ($pluginId <= 0) {
            return '';
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $queryBuilder->getRestrictions()->removeAll();

        $flexForm = $queryBuilder
            ->select('pi_flexform')
            ->from('tt_content')
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($pluginId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('deleted', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->executeQuery()
            ->fetchOne();

        return is_string($flexForm) ? $flexForm : '';
    }
}
