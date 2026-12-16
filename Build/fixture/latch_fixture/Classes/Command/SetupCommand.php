<?php

declare(strict_types=1);

namespace F7Media\LatchFixture\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Idempotently builds the fixture page tree and site configuration:
 *
 *  - the "main" site (root page 1, already created by `typo3 setup`) gets a
 *    "Books" storage folder and a "Search" page carrying EXT:solr's results
 *    plugin, plus the Solr connection and the f7media/latch-fixture set
 *    written into config/sites/main/config.yaml;
 *  - a second site ("second") is created from scratch with its own root
 *    page, "Books" folder and "Search" page, sharing the same Solr core -
 *    this is the D16 spike / scope-test fixture (two sites, one core);
 *  - a frontend user group "members" is created for the fe_group scope
 *    fixtures (a handful of book records get restricted to it after import,
 *    see Build/setup.sh).
 *
 * Raw ConnectionPool inserts are used instead of the DataHandler: this is
 * fixture-only, throwaway data with no versioning/reference-index needs, and
 * it keeps the command usable without a Backend user context on the CLI.
 */
#[AsCommand(
    name: 'latch:fixture:setup',
    description: 'Builds the fixture page tree, the second site and the "members" frontend group.',
)]
class SetupCommand extends Command
{
    private const SYSFOLDER = 254;
    private const STANDARD_PAGE = 1;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = time();

        // --- main site -----------------------------------------------------
        $mainRootPid = 1;
        $mainBooksPid = $this->ensurePage($mainRootPid, 'Books', self::SYSFOLDER, '/books', $now);
        $mainSearchPid = $this->ensurePage($mainRootPid, 'Search', self::STANDARD_PAGE, '/search', $now);
        $this->ensureSearchContentElement($mainSearchPid, $now);
        // The main site runs the product, the second site stays on vanilla EXT:solr rendering,
        // so the dev instance always has a baseline to compare against.
        $this->writeSiteConfig('main', $mainRootPid, 'https://latch.ddev.site/', 'core_en', withProduct: true);
        $this->enableProductRendering('main');
        $this->writePageTyposcript('main');

        // --- "members" frontend group ---------------------------------------
        $membersGroupUid = $this->ensureFrontendGroup('members', $now);

        // --- second site, sharing the same Solr core ------------------------
        $secondRootPid = $this->ensureSecondSiteRoot($now);
        $secondBooksPid = $this->ensurePage($secondRootPid, 'Books', self::SYSFOLDER, '/books', $now);
        $secondSearchPid = $this->ensurePage($secondRootPid, 'Search', self::STANDARD_PAGE, '/search', $now);
        $this->ensureSearchContentElement($secondSearchPid, $now);
        $this->writeSiteConfig('second', $secondRootPid, 'https://latch.ddev.site/second/', 'core_en');
        $this->writePageTyposcript('second');

        $io->table(
            ['Key', 'Value'],
            [
                ['main root pid', (string)$mainRootPid],
                ['main books pid', (string)$mainBooksPid],
                ['main search pid', (string)$mainSearchPid],
                ['second root pid', (string)$secondRootPid],
                ['second books pid', (string)$secondBooksPid],
                ['second search pid', (string)$secondSearchPid],
                ['members fe_group uid', (string)$membersGroupUid],
            ],
        );

        // Machine-readable lines for Build/setup.sh to pick up via grep/cut.
        $output->writeln(sprintf('FIXTURE_MAIN_BOOKS_PID=%d', $mainBooksPid));
        $output->writeln(sprintf('FIXTURE_SECOND_BOOKS_PID=%d', $secondBooksPid));
        $output->writeln(sprintf('FIXTURE_MEMBERS_GROUP_UID=%d', $membersGroupUid));

        $io->success('Fixture page tree, second site and members group are in place.');

        return Command::SUCCESS;
    }

    /**
     * Finds a page by (pid, title, doktype), creating it if missing.
     */
    private function ensurePage(int $pid, string $title, int $doktype, string $slug, int $now): int
    {
        $connection = $this->connectionPool->getConnectionForTable('pages');
        $existing = $connection->select(['uid'], 'pages', ['pid' => $pid, 'title' => $title, 'doktype' => $doktype])
            ->fetchOne();
        if ($existing !== false) {
            return (int)$existing;
        }

        $connection->insert('pages', [
            'pid' => $pid,
            'title' => $title,
            'doktype' => $doktype,
            'slug' => $slug,
            'perms_everybody' => 31,
            'tstamp' => $now,
            'crdate' => $now,
            'sorting' => 0,
        ]);

        return (int)$connection->lastInsertId();
    }

    private function ensureSecondSiteRoot(int $now): int
    {
        $connection = $this->connectionPool->getConnectionForTable('pages');
        $existing = $connection->select(['uid'], 'pages', ['pid' => 0, 'title' => 'Second', 'is_siteroot' => 1])
            ->fetchOne();
        if ($existing !== false) {
            return (int)$existing;
        }

        $connection->insert('pages', [
            'pid' => 0,
            'title' => 'Second',
            'doktype' => self::STANDARD_PAGE,
            'slug' => '/',
            'is_siteroot' => 1,
            'perms_everybody' => 31,
            'tstamp' => $now,
            'crdate' => $now,
            'sorting' => 256,
        ]);

        return (int)$connection->lastInsertId();
    }

    /**
     * Adds a content element with EXT:solr's results plugin (CType
     * "solr_pi_results", registered by ExtensionUtility::configurePlugin in
     * EXT:solr's ext_localconf.php) to the given page, unless one is
     * already there.
     */
    private function ensureSearchContentElement(int $pid, int $now): void
    {
        $connection = $this->connectionPool->getConnectionForTable('tt_content');
        $existing = $connection->select(['uid'], 'tt_content', ['pid' => $pid, 'CType' => 'solr_pi_results'])
            ->fetchOne();
        if ($existing !== false) {
            return;
        }

        $connection->insert('tt_content', [
            'pid' => $pid,
            'CType' => 'solr_pi_results',
            'header' => 'Search',
            'colPos' => 0,
            'tstamp' => $now,
            'crdate' => $now,
            'sorting' => 0,
        ]);
    }

    private function ensureFrontendGroup(string $title, int $now): int
    {
        $connection = $this->connectionPool->getConnectionForTable('fe_groups');
        $existing = $connection->select(['uid'], 'fe_groups', ['title' => $title])->fetchOne();
        if ($existing !== false) {
            return (int)$existing;
        }

        $connection->insert('fe_groups', [
            'title' => $title,
            'tstamp' => $now,
            'crdate' => $now,
        ]);

        return (int)$connection->lastInsertId();
    }

    /**
     * Writes (main) or creates (second) a site configuration YAML file with
     * the EXT:solr connection settings (SiteUtility::getSolrConnectionConfiguration()
     * reads "solr_{property}_{scope}" keys, "solr_core_read" per language)
     * and the f7media/latch-fixture set as a dependency.
     *
     * Uses Symfony\Yaml directly rather than TYPO3's SiteConfiguration write
     * path: that path is built for the backend module's edit form, this is
     * a one-shot fixture generator that also has to *create* config/sites/second
     * from nothing.
     */
    private function writeSiteConfig(string $identifier, int $rootPageId, string $base, string $solrCore, bool $withProduct = false): void
    {
        $path = Environment::getConfigPath() . '/sites/' . $identifier . '/config.yaml';
        $existing = is_file($path) ? Yaml::parseFile($path) : [];

        $dependencies = $existing['dependencies'] ?? ['typo3/fluid-styled-content', 'typo3/fluid-styled-content-css'];
        if (!in_array('f7media/latch-fixture', $dependencies, true)) {
            $dependencies[] = 'f7media/latch-fixture';
        }
        // EXT:solr's own Bootstrap 5 stylesheet: the look EXT:solr has out of the box, which the
        // markup's Bootstrap classes are written for. The product's rootPaths remove Bootstrap's
        // script on pages it renders; the stylesheet stays.
        if (!in_array('apache-solr-for-typo3/solr-bootstrap-css', $dependencies, true)) {
            $dependencies[] = 'apache-solr-for-typo3/solr-bootstrap-css';
        }
        // After the fixture Set, so the product's rootPaths and asset teardown load on top of it.
        if ($withProduct && !in_array('f7media/solr-stateful-search', $dependencies, true)) {
            $dependencies[] = 'f7media/solr-stateful-search';
        }

        $languages = $existing['languages'] ?? [
            [
                'title' => 'English',
                'enabled' => true,
                'languageId' => 0,
                'base' => '/',
                'locale' => 'en_US.UTF-8',
                'navigationTitle' => 'English',
                'flag' => 'us',
            ],
        ];
        foreach ($languages as &$language) {
            if ((int)($language['languageId'] ?? 0) === 0) {
                $language['solr_core_read'] = $solrCore;
            }
        }
        unset($language);

        $config = array_replace($existing, [
            'base' => $base,
            'dependencies' => $dependencies,
            'errorHandling' => $existing['errorHandling'] ?? [],
            'languages' => $languages,
            'rootPageId' => $rootPageId,
            'routes' => $existing['routes'] ?? [],
            'solr_enabled_read' => true,
            'solr_scheme_read' => 'http',
            'solr_host_read' => 'solr',
            'solr_port_read' => 8983,
            'solr_path_read' => '/',
        ]);

        GeneralUtility::mkdir_deep(dirname($path));
        file_put_contents($path, Yaml::dump($config, 8, 2));
    }

    /**
     * Switches the product's rendering on for the whole site. The rollout constants default to
     * off so that activating the Set changes nothing; the dev instance wants the opposite.
     */
    private function enableProductRendering(string $identifier): void
    {
        $path = Environment::getConfigPath() . '/sites/' . $identifier . '/constants.typoscript';
        GeneralUtility::mkdir_deep(dirname($path));
        file_put_contents($path, "plugin.tx_solrstatefulsearch.rendering.enable = 1\nplugin.tx_solrstatefulsearch.settings.permalinks.enable = 1\n");
    }

    /**
     * Writes config/sites/<identifier>/setup.typoscript: the page layout of the fixture sites.
     *
     * Always overwritten, because the fixture owns it: a `<main>` landmark with the page title as
     * `<h1>`, the content inside. That is the least a real site layout provides around a search
     * plugin, and it keeps accessibility checks of the fixture pages reporting the extension's
     * markup rather than a missing page skeleton.
     *
     * Every site needs a root `page = PAGE` object anyway: without one, frontend rendering and
     * EXT:solr's record indexing (which renders a frontend sub-request) fail with "No page
     * configured for type=0" — only once you index or request the page, not on `site:list`.
     */
    private function writePageTyposcript(string $identifier): void
    {
        $path = Environment::getConfigPath() . '/sites/' . $identifier . '/setup.typoscript';
        GeneralUtility::mkdir_deep(dirname($path));
        file_put_contents($path, <<<TYPOSCRIPT
            page = PAGE
            page.10 = COA
            page.10 {
                wrap = <main class="container py-3">|</main>
                10 = TEXT
                10.data = page:title
                10.htmlSpecialChars = 1
                10.wrap = <h1>|</h1>
                20 = CONTENT
                20 {
                    table = tt_content
                    select {
                        orderBy = sorting
                        where = {#colPos}=0
                    }
                }
            }
            TYPOSCRIPT);
    }
}
