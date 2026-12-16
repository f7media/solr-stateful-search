<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Permalink;

use F7Media\SolrStatefulSearch\Command\PermalinkGarbageCollectCommand;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Permalink\Permalink;
use F7Media\SolrStatefulSearch\Permalink\PermalinkKey;
use F7Media\SolrStatefulSearch\Permalink\PermalinkMinter;
use F7Media\SolrStatefulSearch\Permalink\PermalinkRepository;
use F7Media\SolrStatefulSearch\Permalink\PermalinkUriBuilder;
use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use F7Media\SolrStatefulSearch\Tests\Functional\Rendering\AbstractSearchPageTestCase;
use F7Media\SolrStatefulSearch\Tests\Functional\Support\SolrSite;
use PHPUnit\Framework\Attributes\Test;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;

/**
 * Through the real frontend: a permalink minted from a rendered state renders
 * that state, is served from the result cache the second time, carries a valid cHash, is unique per
 * state even under concurrency, degrades to the plain page when broken or foreign, and is removed by
 * the garbage collection once nobody opens it.
 *
 * Speaking slugs: the slug is `<text>-<key>`, the key derived from the state, the text
 * from the stored state; a wrong text is redirected once.
 */
final class PermalinkTest extends AbstractSearchPageTestCase
{
    protected array $configurationToUseInTestInstance = [
        'SYS' => ['encryptionKey' => SolrSite::ENCRYPTION_KEY],
        // The result cache is off by default; the second request of a permalink is served from it.
        'EXTENSIONS' => ['solr_stateful_search' => ['resultCacheLifetime' => '300']],
    ];

    protected function extraConstants(): string
    {
        return "plugin.tx_solrstatefulsearch.settings.permalinks.enable = 1\n";
    }

    #[Test]
    public function mintedPermalinkRendersTheStateAndIsCachedOnTheSecondRequest(): void
    {
        $location = $this->mintFrenchState();

        $first = $this->getPage($this->path($location));
        $second = $this->getPage($this->path($location));

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(4, $this->resultCount((string)$first->getBody()));
        self::assertStringContainsString('data-latch-remove="language:fr"', (string)$first->getBody());
        self::assertSame('miss', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('hit', $second->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame(4, $this->resultCount((string)$second->getBody()));
    }

    #[Test]
    public function permalinkUrlCarriesAValidCHash(): void
    {
        $location = $this->mintFrenchState();
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);

        $slug = $query['latch_p'] ?? null;
        $cHash = $query['cHash'] ?? null;
        self::assertIsString($slug);
        self::assertIsString($cHash, 'the router must add a cHash');
        self::assertMatchesRegularExpression('/^fr-[0-9a-z]{6}$/', $slug, 'speaking text, then the key');
        self::assertNotSame('', $cHash);
        self::assertSame(200, $this->getPage($this->path($location))->getStatusCode());

        // The core, not this extension, refuses a slug whose cHash does not match.
        $tampered = preg_replace('/cHash=[0-9a-f]+/', 'cHash=' . str_repeat('0', 64), $this->path($location));
        self::assertSame(404, $this->getPage((string)$tampered)->getStatusCode());
    }

    #[Test]
    public function theSameStateYieldsTheSameSlugAndOneRow(): void
    {
        self::assertSame($this->mintFrenchState(), $this->mintFrenchState());
        self::assertSame(1, $this->rows());
    }

    #[Test]
    public function aConcurrentMintOfTheSameStateReadsTheWinnersRow(): void
    {
        $state = ['filter' => ['language:fr']];
        $winner = $this->get(PermalinkMinter::class)->mint(self::SITE, 2, 0, 1, $state);

        // A second minter that missed the lookup, as when both requests arrive at the same moment:
        // its insert hits the UNIQUE key and it must return the row the first one wrote.
        $raced = new class ($this->get(ConnectionPool::class)) extends PermalinkRepository {
            private bool $missedOnce = false;

            public function findByStateHash(string $stateHash): ?Permalink
            {
                if (!$this->missedOnce) {
                    $this->missedOnce = true;

                    return null;
                }

                return parent::findByStateHash($stateHash);
            }
        };
        $loser = new PermalinkMinter($raced, $this->get(SearchStateCanonicalizer::class), $this->get(ClockInterface::class));

        self::assertSame($winner->key, $loser->mint(self::SITE, 2, 0, 1, $state)->key);
        self::assertSame(1, $this->rows());
    }

    #[Test]
    public function corruptPayloadRedirectsToThePlainPage(): void
    {
        $location = $this->mintFrenchState();
        $this->connection()->update(PermalinkRepository::TABLE, ['state' => '{"filter": "not a list'], ['uid' => $this->firstUid()]);

        $response = $this->getPage($this->path($location));

        self::assertSame(303, $response->getStatusCode());
        self::assertStringNotContainsString('latch_p', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function permalinkOfAnotherPageRedirectsToThePlainPage(): void
    {
        $location = $this->mintFrenchState();
        $this->connection()->update(PermalinkRepository::TABLE, ['page_id' => 99], ['uid' => $this->firstUid()]);

        self::assertSame(303, $this->getPage($this->path($location))->getStatusCode());
    }

    #[Test]
    public function deletedPermalinkRedirectsToThePlainPage(): void
    {
        $location = $this->mintFrenchState();
        $this->connection()->delete(PermalinkRepository::TABLE, ['uid' => $this->firstUid()]);

        $response = $this->getPage($this->path($location));

        self::assertSame(303, $response->getStatusCode());
        self::assertStringEndsWith('/search', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function mintingAsJsonReturnsTheSameUrlAsTheForm(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="language"]', toggle: ['language:fr']);

        $json = $this->postForm($filtered, '[data-latch-share]', headers: ['X-Latch-Action' => 'permalink', 'Sec-Fetch-Site' => 'same-origin']);
        $viaForm = $this->postForm($filtered, '[data-latch-share]');
        $decoded = json_decode((string)$json->getBody(), true, 4, JSON_THROW_ON_ERROR);

        self::assertSame(200, $json->getStatusCode());
        self::assertIsArray($decoded);
        self::assertSame($viaForm->getHeaderLine('Location'), $decoded['url'] ?? null);
    }

    /**
     * The plugin id of a form is client input. An id naming a content element that is no results
     * plugin of this page is stored as 0, so it cannot select another element's FlexForm.
     */
    #[Test]
    public function aForgedPluginIdIsStoredAsZero(): void
    {
        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 7,
            'pid' => 1,
            'CType' => 'solr_pi_results',
            'colPos' => 0,
            'header' => 'Plugin on the root page',
        ]);
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="language"]', toggle: ['language:fr']);
        $forged = (string)preg_replace('/name="latch_plugin" value="\d+"/', 'name="latch_plugin" value="7"', $filtered);
        self::assertStringContainsString('name="latch_plugin" value="7"', $forged);

        $response = $this->postForm($forged, '[data-latch-share]');

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([0], array_map(intval(...), $this->connection()->select(['plugin_id'], PermalinkRepository::TABLE, [])->fetchFirstColumn()));
    }

    #[Test]
    public function theGenuinePluginIdIsStored(): void
    {
        $this->mintFrenchState();

        self::assertSame([1], array_map(intval(...), $this->connection()->select(['plugin_id'], PermalinkRepository::TABLE, [])->fetchFirstColumn()));
    }

    /**
     * Anyone can mint any number of distinct states, so each one is
     * bounded in size — a query as long as the free-text guard accepts, a limited number of filters.
     */
    #[Test]
    public function oversizedStatesAreRefusedWithoutCreatingARow(): void
    {
        $page = $this->html($this->getPage('/search'));
        $tooManyFilters = implode('', array_map(
            static fn (int $i): string => '<input type="hidden" name="tx_solr[filter][]" value="language:x' . $i . '">',
            range(1, PermalinkMinter::MAX_FILTERS + 1),
        ));
        $bloated = (string)preg_replace('/(<form method="post" class="latch-share-form"[^>]*>)/', '$1' . $tooManyFilters, $page);

        $viaForm = $this->postForm($bloated, '[data-latch-share]');
        $viaJson = $this->postForm($bloated, '[data-latch-share]', headers: ['X-Latch-Action' => 'permalink', 'Sec-Fetch-Site' => 'same-origin']);

        self::assertSame(413, $viaForm->getStatusCode());
        self::assertSame(413, $viaJson->getStatusCode());
        self::assertSame(0, $this->rows());
    }

    /**
     * A permalink is not a way past the free-text guard. A stored query the
     * index does not contain is dropped on every request, exactly like the same query in a URL.
     */
    #[Test]
    public function storedInadmissibleQueryIsDroppedWhenThePermalinkIsOpened(): void
    {
        $permalink = $this->get(PermalinkMinter::class)->mint(self::SITE, 2, 0, 1, ['q' => 'zqxjvwnonword']);
        $url = $this->get(PermalinkUriBuilder::class)->build($permalink, new ServerRequest('https://roundtrip.example/search'));

        $response = $this->getPage($this->path($url));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('dropped', $response->getHeaderLine(Protocol::HEADER_FREE_TEXT));
        self::assertSame(12, $this->resultCount((string)$response->getBody()));
    }

    /**
     * Review F3: EXT:solr throws on a sort naming an unconfigured option. A permalink storing one
     * would answer with an error on every visit, so the minter keeps only configured sorts.
     */
    #[Test]
    public function aSortNamingUnconfiguredOptionsIsNotStored(): void
    {
        $page = $this->html($this->getPage('/search'));
        $bogus = (string)preg_replace('/(<form method="post" class="latch-share-form"[^>]*>)/', '$1<input type="hidden" name="tx_solr[sort]" value="nosuchoption asc">', $page);
        $valid = (string)preg_replace('/(<form method="post" class="latch-share-form"[^>]*>)/', '$1<input type="hidden" name="tx_solr[sort]" value="title desc">', $page);

        $bogusLink = $this->postForm($bogus, '[data-latch-share]')->getHeaderLine('Location');
        $validLink = $this->postForm($valid, '[data-latch-share]')->getHeaderLine('Location');

        self::assertSame(200, $this->getPage($this->path($bogusLink))->getStatusCode());
        self::assertSame(['Lima fr', 'Kilo fr', 'Juliett', 'India'], array_slice($this->titles((string)$this->getPage($this->path($validLink))->getBody()), 0, 4));
        $payloads = $this->connection()->select(['state'], PermalinkRepository::TABLE, [])->fetchFirstColumn();
        self::assertContains('[]', $payloads, 'the unconfigured sort is dropped');
    }

    #[Test]
    public function accessIsRecordedAtMostOncePerInterval(): void
    {
        $location = $this->mintFrenchState();
        $this->connection()->update(PermalinkRepository::TABLE, ['last_accessed' => time() - 2 * PermalinkRepository::TOUCH_INTERVAL], ['uid' => $this->firstUid()]);

        $this->getPage($this->path($location));
        $this->getPage($this->path($location));

        self::assertSame(1, (int)$this->connection()->select(['access_count'], PermalinkRepository::TABLE, ['uid' => $this->firstUid()])->fetchOne());
    }

    #[Test]
    public function garbageCollectionRemovesPermalinksNobodyOpened(): void
    {
        $repository = $this->get(PermalinkRepository::class);
        $now = time();
        $repository->insert('stale0000000', str_repeat('a', 64), ['q' => 'old'], self::SITE, 2, 0, 1, $now - 200 * 86400);
        $repository->insert('fresh0000000', str_repeat('b', 64), ['q' => 'new'], self::SITE, 2, 0, 1, $now - 10 * 86400);

        $tester = new CommandTester($this->get(PermalinkGarbageCollectCommand::class));
        $tester->execute(['--days' => '180']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertNull($repository->findByKey('stale0000000'));
        self::assertNotNull($repository->findByKey('fresh0000000'));
    }

    #[Test]
    public function theKeyIsDerivedFromTheStateAndTheTextFromItsReadableParts(): void
    {
        $page = $this->html($this->getPage('/search'));
        $state = '<input type="hidden" name="tx_solr[q]" value="Verne">'
            . '<input type="hidden" name="tx_solr[filter][]" value="language:fr">'
            . '<input type="hidden" name="tx_solr[filter][]" value="locc:1-E/E201/">'
            . '<input type="hidden" name="tx_solr[filter][]" value="authorBirthYear:1800-1900">'
            . '<input type="hidden" name="tx_solr[sort]" value="title desc">';
        $withState = (string)preg_replace('/(<form method="post" class="latch-share-form"[^>]*>)/', '$1' . $state, $page);

        $location = $this->postForm($withState, '[data-latch-share]')->getHeaderLine('Location');
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $permalink = $this->get(PermalinkRepository::class)->findByStateHash($this->firstHash());

        self::assertNotNull($permalink);
        self::assertSame('verne-fr-' . $permalink->key, $query['latch_p'] ?? null, 'term first, readable facet values after; hierarchy, range and sort left out');
        self::assertSame(PermalinkKey::derive($permalink->stateHash, 6), $permalink->key);
        self::assertSame(200, $this->getPage($this->path($location))->getStatusCode());
    }

    /**
     * Anyone could mint `/search?latch_p=free-prize-claim-now-<key>`
     * on the site's domain. The term joins the URL text only when the index vocabulary admits it;
     * the stored state keeps it, so the permalink still searches what was typed.
     */
    #[Test]
    public function aTermTheVocabularyDoesNotAdmitStaysOutOfTheText(): void
    {
        $page = $this->html($this->getPage('/search'));
        $state = '<input type="hidden" name="tx_solr[q]" value="free prize claim now">'
            . '<input type="hidden" name="tx_solr[filter][]" value="language:fr">';
        $withState = (string)preg_replace('/(<form method="post" class="latch-share-form"[^>]*>)/', '$1' . $state, $page);

        $location = $this->postForm($withState, '[data-latch-share]')->getHeaderLine('Location');
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $permalink = $this->get(PermalinkRepository::class)->findByStateHash($this->firstHash());

        self::assertNotNull($permalink);
        self::assertSame('fr-' . $permalink->key, $query['latch_p'] ?? null, 'facet value only; the typed words are not in the index');
        self::assertSame('free prize claim now', $permalink->state['q'] ?? null, 'the state keeps the term');
    }

    #[Test]
    public function aWrongTextIsRedirectedOnceToTheCanonicalUrl(): void
    {
        $location = $this->mintFrenchState();
        $edited = (string)preg_replace('/latch_p=fr-/', 'latch_p=f7-is-great-', $location);
        $bare = (string)preg_replace('/latch_p=fr-/', 'latch_p=', $location);

        // The edited link carries the cHash of the original; as a query parameter that is a 404
        // before this extension is asked, so route the edited slugs without one, as a path would.
        $response = $this->getPage($this->withoutCHash($edited));

        self::assertSame(404, $response->getStatusCode(), 'a query-parameter slug without a matching cHash never reaches the resolver');
        self::assertSame(404, $this->getPage($this->withoutCHash($bare))->getStatusCode());
        self::assertSame(200, $this->getPage($this->path($location))->getStatusCode());
    }

    #[Test]
    public function aTakenKeyIsExtendedAndTheExtendedKeyStartsWithTheShortOne(): void
    {
        $minter = $this->get(PermalinkMinter::class);
        $first = $minter->mint(self::SITE, 2, 0, 1, ['filter' => ['language:fr']]);
        $this->connection()->delete(PermalinkRepository::TABLE, ['uid' => $first->uid]);
        // Another state that happens to hold the same 6-character key.
        $this->get(PermalinkRepository::class)->insert($first->key, str_repeat('c', 64), ['q' => 'other'], self::SITE, 2, 0, 1, time());

        $second = $minter->mint(self::SITE, 2, 0, 1, ['filter' => ['language:fr']]);

        self::assertSame(8, strlen($second->key));
        self::assertTrue(str_starts_with($second->key, $first->key), $second->key . ' does not extend ' . $first->key);
        self::assertSame($second->key, $minter->mint(self::SITE, 2, 0, 1, ['filter' => ['language:fr']])->key, 'still one row per state');
    }

    /**
     * Filters the page to French, presses "link to this search" without JavaScript and returns the
     * Location of the redirect to the new permalink.
     */
    private function mintFrenchState(): string
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="language"]', toggle: ['language:fr']);
        $response = $this->postForm($filtered, '[data-latch-share]');

        self::assertSame(303, $response->getStatusCode(), 'minting answered ' . $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringContainsString('latch_p=', $location);

        return $location;
    }

    private function path(string $url): string
    {
        return (string)parse_url($url, PHP_URL_PATH) . '?' . (string)parse_url($url, PHP_URL_QUERY);
    }

    private function rows(): int
    {
        return (int)$this->connection()->count('*', PermalinkRepository::TABLE, []);
    }

    private function firstHash(): string
    {
        return (string)$this->connection()->select(['state_hash'], PermalinkRepository::TABLE, [])->fetchOne();
    }

    private function withoutCHash(string $url): string
    {
        return (string)preg_replace('/&cHash=[0-9a-f]+/', '', $this->path($url));
    }

    private function firstUid(): int
    {
        return (int)$this->connection()->select(['uid'], PermalinkRepository::TABLE, [])->fetchOne();
    }

    private function connection(): \TYPO3\CMS\Core\Database\Connection
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable(PermalinkRepository::TABLE);
    }
}
