<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Search;

use ApacheSolrForTypo3\Solr\Domain\Search\Query\Query;
use ApacheSolrForTypo3\Solr\System\Configuration\TypoScriptConfiguration;
use F7Media\SolrStatefulSearch\Search\ScopedQueryFactory;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Against a live Solr core: the suggest and stats queries this extension sends
 * on its own must see exactly what the vendor search sees, no more. Fixture: see the parent class.
 *
 * The unscoped baseline replays the query shape the extension used before the spike (`*:*` plus
 * facet.prefix or stats, nothing else). It must see all four probes, or the fixture proves nothing.
 */
final class ScopedQueryFactoryTest extends AbstractSolrFixtureTestCase
{
    #[Test]
    public function unscopedBaselineLeaksEveryProbeTerm(): void
    {
        $query = GeneralUtility::makeInstance(Query::class);
        $query->setQuery('*:*');
        $query->setRows(0);
        $query->addParam('facet', 'on');
        $query->addParam('facet.field', 'spell');
        $query->addParam('facet.prefix', 'zyx');
        $query->addParam('facet.mincount', '1');

        self::assertSame(
            ['zyxfiltered', 'zyxpublic', 'zyxrestricted', 'zyxsecondsite'],
            $this->facetTerms($query, 'spell'),
        );
    }

    #[Test]
    public function scopedSuggestReturnsOnlyTheCurrentSitesPublicVocabulary(): void
    {
        $query = $this->subject()->suggest($this->configuration(), self::ALPHA_PAGE, [], 'zyx', 10);

        self::assertSame(['zyxpublic'], $this->facetTerms($query, 'spell'));
    }

    #[Test]
    public function scopedSuggestAdmitsRestrictedVocabularyToMembersOnly(): void
    {
        $query = $this->subject()->suggest($this->configuration(), self::ALPHA_PAGE, [self::RESTRICTED_GROUP], 'zyx', 10);

        self::assertSame(['zyxpublic', 'zyxrestricted'], $this->facetTerms($query, 'spell'));
    }

    #[Test]
    public function scopedSuggestOnTheSecondSiteSeesOnlyThatSite(): void
    {
        $query = $this->subject()->suggest($this->configuration(), self::BETA_PAGE, [], 'zyx', 10);

        self::assertSame(['zyxsecondsite'], $this->facetTerms($query, 'spell'));
    }

    #[Test]
    public function scopedSuggestSplitsOffTheLastWordAsPrefix(): void
    {
        // EXT:solr's SuggestQuery treats "zyxpublic zy" as query "zyxpublic" plus prefix "zy",
        // so a multi-word input still suggests (plan §3.3, "multi-word suggest prefix").
        $query = $this->subject()->suggest($this->configuration(), self::ALPHA_PAGE, [], 'zyxpublic zyx', 10);

        self::assertSame(['zyxpublic'], $this->facetTerms($query, 'spell'));
    }

    #[Test]
    public function unscopedBaselineStatsSpanEveryProbeDocument(): void
    {
        $query = GeneralUtility::makeInstance(Query::class);
        $query->setQuery('*:*');
        $query->setRows(0);
        $query->getStats()->createField(self::FIELD_YEAR);

        self::assertSame(['min' => 1066.0, 'max' => 3500.0], $this->stats($query));
    }

    #[Test]
    public function scopedStatsSpanOnlyTheCurrentSitesPublicDocuments(): void
    {
        $query = $this->subject()->stats($this->configuration(), self::ALPHA_PAGE, [], self::FIELD_YEAR);

        self::assertSame(['min' => 1950.0, 'max' => 1990.0], $this->stats($query));
    }

    #[Test]
    public function scopedStatsIncludeRestrictedDocumentsForMembers(): void
    {
        $query = $this->subject()->stats($this->configuration(), self::ALPHA_PAGE, [self::RESTRICTED_GROUP], self::FIELD_YEAR);

        self::assertSame(['min' => 1066.0, 'max' => 1990.0], $this->stats($query));
    }

    #[Test]
    public function scopedStatsOnTheSecondSiteSeeOnlyThatSite(): void
    {
        $query = $this->subject()->stats($this->configuration(), self::BETA_PAGE, [], self::FIELD_YEAR);

        self::assertSame(['min' => 2999.0, 'max' => 2999.0], $this->stats($query));
    }

    private function subject(): ScopedQueryFactory
    {
        return new ScopedQueryFactory();
    }

    private function configuration(): TypoScriptConfiguration
    {
        return new TypoScriptConfiguration($this->setupArray());
    }
}
