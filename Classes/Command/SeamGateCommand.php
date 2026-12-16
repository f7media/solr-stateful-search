<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Command;

use ApacheSolrForTypo3\Solr\ConnectionManager;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\Facets\AbstractFacet;
use ApacheSolrForTypo3\Solr\Domain\Search\ResultSet\SearchResultSet;
use ApacheSolrForTypo3\Solr\FrontendEnvironment;
use F7Media\SolrStatefulSearch\Search\PluginConfigurationFactory;
use F7Media\SolrStatefulSearch\Search\PluginRecordFinder;
use F7Media\SolrStatefulSearch\Search\ScopedQueryFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Proves the EXT:solr facet seam round-trips against a live index.
 *
 * The forms post each facet item's `getUriValue()` back as `tx_solr[filter][]=<facet>:<value>`.
 * `getUriValue()` is abstract on `AbstractFacetItem`, with a different implementation per facet
 * family, so whether the value it returns is one the vendor accepts back as a filter is a fact
 * about the installed EXT:solr, not something to assume. This command checks it, per facet, for
 * one plugin instance.
 *
 * In-process: the same `SearchResultSetService` the vendor controller uses, built from the page's
 * TypoScript (EXT:solr's own CLI configuration loader) plus the plugin's FlexForm overlay, so the
 * scope matches what the page renders. No HTTP, no token, no dependency on the site being
 * reachable from the machine running it.
 *
 * Sequence:
 *   1. Baseline search with no filter → total and facets.
 *   2. For each option-like facet, post one item's `getUriValue()` back as a filter; the total
 *      must equal the item's count (a filter that was ignored returns the baseline).
 *   3. For each numeric range facet, split the index bounds in two and post both halves; they must
 *      sum to the documents carrying the field, which an ignored filter cannot do (it returns the
 *      baseline twice). Date ranges are skipped here and covered by the rendering tests.
 *
 * Re-run it after any EXT:solr upgrade. The searches and probes are {@see SeamProbe}'s.
 *
 * @internal
 */
#[AsCommand(
    name: 'solr-stateful-search:seamgate',
    description: 'Asserts that every facet value of a search plugin round-trips as a filter against the live index.',
)]
final class SeamGateCommand extends Command
{
    public function __construct(
        private readonly ConnectionManager $connectionManager,
        private readonly PluginConfigurationFactory $configurationFactory,
        private readonly PluginRecordFinder $pluginFinder,
        private readonly ScopedQueryFactory $queryFactory,
        private readonly SiteFinder $siteFinder,
        private readonly FrontendEnvironment $frontendEnvironment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('page', 'p', InputOption::VALUE_REQUIRED, 'Page uid carrying the search plugin (required)')
            ->addOption('language', 'l', InputOption::VALUE_REQUIRED, 'Language uid', '0')
            ->addOption('plugin', null, InputOption::VALUE_REQUIRED, 'tt_content uid of the plugin (auto-detected if omitted)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pageId = (int)$input->getOption('page');
        $languageId = (int)$input->getOption('language');

        if ($pageId <= 0) {
            $io->error('--page is required: the uid of the page carrying the search plugin.');

            return Command::INVALID;
        }

        $pluginId = $input->getOption('plugin') !== null
            ? (int)$input->getOption('plugin')
            : $this->pluginFinder->findOnPage($pageId);

        if ($pluginId === 0) {
            $io->error(sprintf('No %s content element found on page %d.', PluginRecordFinder::PLUGIN_CTYPE, $pageId));

            return Command::FAILURE;
        }

        try {
            $this->provideFrontendRequest($pageId, $languageId);
            $probe = new SeamProbe(
                $this->configurationFactory->withPluginFlexForm(
                    $this->frontendEnvironment->getSolrConfigurationFromPageId($pageId, $languageId),
                    $pluginId,
                ),
                $this->connectionManager->getConnectionByPageId($pageId, $languageId),
                $this->queryFactory,
                $pageId,
                $languageId,
            );
        } catch (\Throwable $throwable) {
            $io->error('Could not build the search context: ' . $throwable->getMessage());

            return Command::FAILURE;
        }

        $io->title('Seam gate');
        $io->definitionList(['page uid' => $pageId], ['language' => $languageId], ['plugin tt_content uid' => $pluginId]);

        $baseline = $probe->baseline();
        $baselineTotal = $baseline->getAllResultCount();
        $facets = array_values(array_filter(
            iterator_to_array($baseline->getFacets()->getAvailable()),
            static fn (mixed $facet): bool => $facet instanceof AbstractFacet,
        ));

        $io->writeln(sprintf('Baseline: <info>%d</info> results, <info>%d</info> facets.', $baselineTotal, count($facets)));
        if ($io->isVerbose()) {
            $this->listUsedQuery($io, $baseline);
        }

        if ($baselineTotal === 0 || $facets === []) {
            $io->error('Baseline has no results or no facets — the plugin scope or the index is wrong.');

            return Command::FAILURE;
        }

        $rows = [];
        $failures = 0;

        foreach ($facets as $facet) {
            $result = $probe->probe($facet, $baselineTotal);
            if ($result->verdict === ProbeVerdict::Fail) {
                $failures++;
            }
            $rows[] = [$facet->getName(), $facet->getType(), $result->posted, $result->observed, $this->verdictLabel($result)];
        }

        $io->table(['facet', 'type', 'posted value', 'observed', 'verdict'], $rows);

        if ($failures > 0) {
            $io->error(sprintf('%d facet(s) failed the round-trip.', $failures));

            return Command::FAILURE;
        }

        $io->success('Every facet value round-trips as a filter against the live index.');

        return Command::SUCCESS;
    }

    /**
     * EXT:solr's facet parsers render `renderingInstruction` labels with a ContentObjectRenderer
     * they create without a request, relying on the `TYPO3_REQUEST` fallback that TYPO3 14
     * deprecates (removed in v15). In CLI there is no such request, so one is built for the page:
     * site, language and routing, as page resolution would set them.
     */
    private function provideFrontendRequest(int $pageId, int $languageId): void
    {
        $site = $this->siteFinder->getSiteByPageId($pageId);
        $language = $site->getLanguageById($languageId);
        $uri = $site->getRouter()->generateUri($pageId, ['_language' => $languageId]);

        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest($uri, 'GET')
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('site', $site)
            ->withAttribute('language', $language)
            ->withAttribute('routing', new PageArguments($pageId, '0', []));
    }

    private function listUsedQuery(SymfonyStyle $io, SearchResultSet $baseline): void
    {
        $usedQuery = $baseline->getUsedQuery();
        if ($usedQuery === null) {
            return;
        }

        $filters = [];
        foreach ($usedQuery->getFilterQueries() as $key => $filterQuery) {
            $filters[] = $key . ': ' . $filterQuery->getQuery();
        }
        $io->listing(['q: ' . $usedQuery->getQuery(), 'q.alt: ' . $usedQuery->getEDisMax()->getQueryAlternative(), ...$filters, 'params: ' . json_encode($usedQuery->getParams(), JSON_UNESCAPED_SLASHES)]);
    }

    private function verdictLabel(ProbeResult $result): string
    {
        return match ($result->verdict) {
            ProbeVerdict::Pass => '<info>PASS</info>',
            ProbeVerdict::Fail => '<error>FAIL</error>',
            ProbeVerdict::Skip => '<comment>SKIP (' . $result->reason . ')</comment>',
        };
    }
}
