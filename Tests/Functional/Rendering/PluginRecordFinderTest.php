<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use F7Media\SolrStatefulSearch\Search\PluginRecordFinder;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see PluginRecordFinder::verifiedOnPage()} against real records: a posted plugin id counts
 * only for a visible results plugin on the page it is posted to.
 */
final class PluginRecordFinderTest extends AbstractSearchPageTestCase
{
    private const int RESULTS_PLUGIN = 1;

    private const int PLUGIN_ON_OTHER_PAGE = 10;

    private const int NO_RESULTS_PLUGIN = 11;

    private const int HIDDEN_PLUGIN = 12;

    private const int DELETED_PLUGIN = 13;

    private const int TRANSLATED_PAGE = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $rows = [
            [self::PLUGIN_ON_OTHER_PAGE, 1, 'solr_pi_results', 0, 0],
            [self::NO_RESULTS_PLUGIN, 2, 'header', 0, 0],
            [self::HIDDEN_PLUGIN, 2, 'solr_pi_results', 1, 0],
            [self::DELETED_PLUGIN, 2, 'solr_pi_results', 0, 1],
        ];
        foreach ($rows as [$uid, $pid, $cType, $hidden, $deleted]) {
            $connection->insert('tt_content', [
                'uid' => $uid,
                'pid' => $pid,
                'CType' => $cType,
                'colPos' => 0,
                'header' => 'Record ' . $uid,
                'hidden' => $hidden,
                'deleted' => $deleted,
            ]);
        }
        $this->getConnectionPool()->getConnectionForTable('pages')->insert('pages', [
            'uid' => self::TRANSLATED_PAGE,
            'pid' => 1,
            'title' => 'Suche',
            'slug' => '/suche',
            'doktype' => 1,
            'sys_language_uid' => 1,
            'l10n_parent' => 2,
        ]);
    }

    #[Test]
    public function theResultsPluginOnItsOwnPageIsVerified(): void
    {
        self::assertSame(self::RESULTS_PLUGIN, $this->get(PluginRecordFinder::class)->verifiedOnPage(self::RESULTS_PLUGIN, 2));
    }

    #[Test]
    public function theResultsPluginIsVerifiedOnTheTranslatedPage(): void
    {
        self::assertSame(self::RESULTS_PLUGIN, $this->get(PluginRecordFinder::class)->verifiedOnPage(self::RESULTS_PLUGIN, self::TRANSLATED_PAGE));
    }

    #[Test]
    public function aPluginOfAnotherPageIsNotVerified(): void
    {
        self::assertSame(0, $this->get(PluginRecordFinder::class)->verifiedOnPage(self::PLUGIN_ON_OTHER_PAGE, 2));
    }

    #[Test]
    public function aContentElementOfAnotherTypeIsNotVerified(): void
    {
        self::assertSame(0, $this->get(PluginRecordFinder::class)->verifiedOnPage(self::NO_RESULTS_PLUGIN, 2));
    }

    #[Test]
    public function aHiddenPluginIsNotVerified(): void
    {
        self::assertSame(0, $this->get(PluginRecordFinder::class)->verifiedOnPage(self::HIDDEN_PLUGIN, 2));
    }

    #[Test]
    public function aDeletedPluginIsNotVerified(): void
    {
        self::assertSame(0, $this->get(PluginRecordFinder::class)->verifiedOnPage(self::DELETED_PLUGIN, 2));
    }

    #[Test]
    public function aMissingRecordIsNotVerified(): void
    {
        self::assertSame(0, $this->get(PluginRecordFinder::class)->verifiedOnPage(9999, 2));
    }

    #[Test]
    public function uidZeroAndPageZeroAreNotVerified(): void
    {
        $finder = $this->get(PluginRecordFinder::class);

        self::assertSame(0, $finder->verifiedOnPage(0, 2));
        self::assertSame(0, $finder->verifiedOnPage(self::RESULTS_PLUGIN, 0));
    }
}
