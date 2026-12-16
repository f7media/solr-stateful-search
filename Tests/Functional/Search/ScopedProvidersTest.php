<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Search;

use F7Media\SolrStatefulSearch\Search\FieldStatsService;
use F7Media\SolrStatefulSearch\Search\FreeTextVocabulary;
use F7Media\SolrStatefulSearch\Search\SuggestProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;

/**
 * The providers the extension actually calls — autocomplete, the free-text
 * vocabulary check and range bounds — answer from the current site's documents the visitor may
 * read, against a live core. Fixture: see the parent class.
 *
 * Also H7: a real word that is a prefix of ten more frequent words (`zyxvir` next to
 * `zyxvir00`…`zyxvir10`) must still be admissible. A frequency-ordered top-10 misses it.
 */
final class ScopedProvidersTest extends AbstractSolrFixtureTestCase
{
    protected function additionalDocuments(string $alphaSiteHash, string $betaSiteHash): array
    {
        $documents = [$this->document('vir', 'latch_spike', $alphaSiteHash, 'r:0', 'zyxvir', 1970)];

        for ($i = 0; $i <= 10; $i++) {
            $word = sprintf('zyxvir%02d', $i);
            foreach ([1, 2, 3] as $copy) {
                $documents[] = $this->document($word . '-' . $copy, 'latch_spike', $alphaSiteHash, 'r:0', $word, 1970);
            }
        }

        return $documents;
    }

    #[Test]
    public function suggestOffersOnlyTheCurrentSitesPublicVocabulary(): void
    {
        $terms = $this->get(SuggestProvider::class)->suggest($this->request(self::ALPHA_PAGE), 0, 'zyxp', 10);

        self::assertSame(['zyxpublic'], $terms);
        self::assertSame([], $this->get(SuggestProvider::class)->suggest($this->request(self::ALPHA_PAGE), 0, 'zyxr', 10));
        self::assertSame([], $this->get(SuggestProvider::class)->suggest($this->request(self::ALPHA_PAGE), 0, 'zyxs', 10));
        self::assertSame([], $this->get(SuggestProvider::class)->suggest($this->request(self::ALPHA_PAGE), 0, 'zyxf', 10));
    }

    #[Test]
    public function suggestOffersRestrictedVocabularyToMembers(): void
    {
        $this->actAsMember();

        self::assertSame(['zyxrestricted'], $this->get(SuggestProvider::class)->suggest($this->request(self::ALPHA_PAGE), 0, 'zyxr', 10));
    }

    #[Test]
    public function suggestOnTheSecondSiteOffersOnlyItsVocabulary(): void
    {
        self::assertSame(['zyxsecondsite'], $this->get(SuggestProvider::class)->suggest($this->request(self::BETA_PAGE), 0, 'zyx', 10));
    }

    #[Test]
    public function suggestKeepsTheLeadingWordsOfMultiWordInput(): void
    {
        self::assertSame(['zyxpublic zyxpublic'], $this->get(SuggestProvider::class)->suggest($this->request(self::ALPHA_PAGE), 0, 'zyxpublic zyxpub', 10));
    }

    /**
     * The suggest cache must keep scopes apart: the same prefix answered for an anonymous visitor
     * must not be served to a member, nor to another site, from the cache.
     */
    #[Test]
    public function suggestCacheKeepsScopesApart(): void
    {
        $provider = $this->get(SuggestProvider::class);

        $anonymous = $provider->suggest($this->request(self::ALPHA_PAGE), 0, 'zyx', 20);
        self::assertContains('zyxpublic', $anonymous);
        self::assertNotContains('zyxrestricted', $anonymous);
        self::assertNotContains('zyxsecondsite', $anonymous);
        self::assertSame(['zyxsecondsite'], $provider->suggest($this->request(self::BETA_PAGE), 0, 'zyx', 20));

        $this->actAsMember();

        self::assertContains('zyxrestricted', $provider->suggest($this->request(self::ALPHA_PAGE), 0, 'zyx', 20));
        self::assertTrue($this->get(FreeTextVocabulary::class)->admits($this->request(self::ALPHA_PAGE), 0, 'zyxrestricted'));
    }

    #[Test]
    public function vocabularyCheckAdmitsOnlyTermsInScope(): void
    {
        $vocabulary = $this->get(FreeTextVocabulary::class);
        $alpha = $this->request(self::ALPHA_PAGE);

        self::assertTrue($vocabulary->admits($alpha, 0, 'zyxpublic'));
        self::assertFalse($vocabulary->admits($alpha, 0, 'zyxrestricted'), 'restricted vocabulary admitted');
        self::assertFalse($vocabulary->admits($alpha, 0, 'zyxsecondsite'), 'second-site vocabulary admitted');
        self::assertFalse($vocabulary->admits($alpha, 0, 'zyxfiltered'), 'TypoScript-filtered vocabulary admitted');
        self::assertFalse($vocabulary->admits($alpha, 0, 'zyxpublic zyxnowhere'), 'every word must be indexed');
    }

    #[Test]
    public function vocabularyCheckAdmitsAWordThatPrefixesMoreFrequentWords(): void
    {
        $provider = $this->get(SuggestProvider::class);
        $alpha = $this->request(self::ALPHA_PAGE);

        // Precondition: by frequency, the word itself is not among the top ten completions.
        self::assertNotContains('zyxvir', $provider->suggest($alpha, 0, 'zyxvir', 10));

        $vocabulary = $this->get(FreeTextVocabulary::class);
        self::assertTrue($vocabulary->admits($alpha, 0, 'zyxvir'));
        self::assertFalse($vocabulary->admits($alpha, 0, 'zyxvi'), 'a mere prefix is not a term');
    }

    #[Test]
    public function rangeBoundsSpanOnlyTheCurrentSitesPublicDocuments(): void
    {
        $stats = $this->get(FieldStatsService::class)->forField($this->request(self::ALPHA_PAGE), 0, self::FIELD_YEAR);

        self::assertSame(['min' => 1950.0, 'max' => 1990.0], $stats);
    }

    #[Test]
    public function rangeBoundsIncludeRestrictedDocumentsForMembers(): void
    {
        $this->actAsMember();

        $stats = $this->get(FieldStatsService::class)->forField($this->request(self::ALPHA_PAGE), 0, self::FIELD_YEAR);

        self::assertSame(['min' => 1066.0, 'max' => 1990.0], $stats);
    }

    /**
     * Bounds are cached across requests, but never across scopes: an anonymous visitor's cached
     * bounds are not served to a member, whose access groups reach the restricted document.
     */
    #[Test]
    public function cachedRangeBoundsStayWithinTheirScope(): void
    {
        $rows = fn (): int => (int)$this->getConnectionPool()->getConnectionForTable('cache_solr_stateful_search_suggest')
            ->count('*', 'cache_solr_stateful_search_suggest', []);
        $before = $rows();

        // A new service per call (shared: false), so only the cache can carry an answer over.
        $anonymous = $this->get(FieldStatsService::class)->forField($this->request(self::ALPHA_PAGE), 0, self::FIELD_YEAR);
        self::assertSame($before + 1, $rows(), 'the bounds are cached');
        self::assertSame($anonymous, $this->get(FieldStatsService::class)->forField($this->request(self::ALPHA_PAGE), 0, self::FIELD_YEAR));
        self::assertSame($before + 1, $rows(), 'the second call reads the entry');

        $this->actAsMember();

        self::assertSame(['min' => 1066.0, 'max' => 1990.0], $this->get(FieldStatsService::class)->forField($this->request(self::ALPHA_PAGE), 0, self::FIELD_YEAR));
        self::assertSame(['min' => 1950.0, 'max' => 1990.0], $anonymous);
    }

    #[Test]
    public function missingBoundsAreNotCached(): void
    {
        $rows = fn (): int => (int)$this->getConnectionPool()->getConnectionForTable('cache_solr_stateful_search_suggest')
            ->count('*', 'cache_solr_stateful_search_suggest', []);
        $before = $rows();

        $stats = $this->get(FieldStatsService::class)->forField($this->request(self::ALPHA_PAGE), 0, 'latchspike_nowhere_intS');

        self::assertSame(['min' => 0.0, 'max' => 0.0], $stats);
        self::assertSame($before, $rows());
    }

    #[Test]
    public function rangeBoundsOnTheSecondSiteSpanOnlyThatSite(): void
    {
        $stats = $this->get(FieldStatsService::class)->forField($this->request(self::BETA_PAGE), 0, self::FIELD_YEAR);

        self::assertSame(['min' => 2999.0, 'max' => 2999.0], $stats);
    }

    private function request(int $pageId): ServerRequestInterface
    {
        $site = $this->get(SiteFinder::class)->getSiteByPageId($pageId);
        $typoScript = new FrontendTypoScript(new RootNode(), [], [], []);
        // Both, as the core sets them together after a render: `hasSetup()` looks at the tree,
        // `getSetupArray()` at the array, and the providers refuse a request without a setup.
        $typoScript->setSetupTree(new RootNode());
        $typoScript->setSetupArray($this->setupArray());

        return new ServerRequest((string)$site->getBase(), 'POST')
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->withAttribute('routing', new PageArguments($pageId, '0', []))
            ->withAttribute('frontend.typoscript', $typoScript);
    }

    private function actAsMember(): void
    {
        $this->get(Context::class)->setAspect('frontend.user', new UserAspect(null, [0, -2, self::RESTRICTED_GROUP]));
    }
}
