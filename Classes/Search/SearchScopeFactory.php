<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use ApacheSolrForTypo3\Solr\ConnectionManager;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Resolves the {@see SearchScope} of a frontend request for one plugin instance.
 *
 * Returns null instead of throwing when the request cannot be scoped — no site, no Solr connection
 * for the language, no TypoScript — because every caller degrades to "no suggestions" or "no range
 * bounds", and an exception there would take the page down.
 *
 * @internal
 */
final class SearchScopeFactory
{
    public function __construct(
        private readonly PluginConfigurationFactory $configurationFactory,
        private readonly ConnectionManager $connectionManager,
        private readonly Context $context,
    ) {
    }

    /**
     * @param int $pluginId Default-language tt_content uid whose FlexForm scopes the search; 0 for
     *                      the page's TypoScript alone.
     */
    public function forRequest(ServerRequestInterface $request, int $pluginId): ?SearchScope
    {
        $site = $request->getAttribute('site');
        $arguments = SearchArguments::fromRequest($request);

        if (!$site instanceof Site || $arguments->pageId === 0) {
            return null;
        }

        try {
            $configuration = $this->configurationFactory->forPlugin($request, $arguments->pageId, $pluginId);
            $connection = $this->connectionManager->getConnectionByTypo3Site($site, $arguments->languageId);
        } catch (\Throwable) {
            return null;
        }

        return new SearchScope($configuration, $arguments->pageId, $this->groups(), $connection);
    }

    /**
     * The groups EXT:solr's own AccessComponent uses: the frontend user aspect's group ids.
     *
     * @return list<int>
     */
    private function groups(): array
    {
        $groups = $this->context->getPropertyFromAspect('frontend.user', 'groupIds', [0, -1]);

        return is_array($groups) ? array_values(array_map('intval', $groups)) : [0, -1];
    }
}
