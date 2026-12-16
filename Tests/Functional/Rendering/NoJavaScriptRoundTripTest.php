<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use PHPUnit\Framework\Attributes\Test;

/**
 * Every facet type round-trips without JavaScript — form in the rendered page,
 * POST as a browser without scripting would send it, filtered result. Setup: see the parent class.
 */
final class NoJavaScriptRoundTripTest extends AbstractSearchPageTestCase
{
    #[Test]
    public function initialPageRendersAllDocumentsAndNoStateChangingLinks(): void
    {
        $html = $this->html($this->getPage('/search'));

        self::assertSame(12, $this->resultCount($html));
        self::assertDoesNotMatchRegularExpression('/href="[^"]*tx_solr(%5B|\[)(filter|page|sort|resultsPerPage)/', $html);
    }

    #[Test]
    public function optionFacetRoundTripsAndItsChipRemovesIt(): void
    {
        $page = $this->html($this->getPage('/search'));
        $filtered = $this->submit($page, '[data-latch-facet="language"]', toggle: ['language:fr']);

        self::assertSame(4, $this->resultCount($filtered));
        self::assertStringContainsString('data-latch-facet-panel="language" open', $filtered, 'a facet in use renders open');

        $removed = $this->submit($filtered, '[data-latch-remove="language:fr"]');
        self::assertSame(12, $this->resultCount($removed));
    }

    #[Test]
    public function aNewQueryResetsTheFiltersByDefault(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="language"]', toggle: ['language:fr']);
        $searched = $this->submit($filtered, '[data-latch-search]', fill: ['tx_solr[q]' => '*']);

        self::assertSame(12, $this->resultCount($searched));
    }

    #[Test]
    public function queryGroupFacetRoundTrips(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="issuedDecade"]', toggle: ['issuedDecade:d1990']);

        self::assertSame(3, $this->resultCount($filtered));
    }

    #[Test]
    public function prefixGroupedOptionFacetRoundTrips(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="author"]', toggle: ['author:Verne, Jules']);

        self::assertSame(3, $this->resultCount($filtered));
    }

    #[Test]
    public function hierarchyFacetRoundTrips(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="locc"]', press: 'locc:/P/');

        self::assertSame(5, $this->resultCount($filtered));
    }

    #[Test]
    public function numericRangeFacetRoundTrips(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="authorBirthYear"]', fill: [
            'latch_range_from' => '1800',
            'latch_range_to' => '1829',
        ]);

        // Verne (1828) three times, Hugo (1802) once.
        self::assertSame(4, $this->resultCount($filtered));
    }

    #[Test]
    public function dateRangeFacetRoundTrips(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="issuedRange"]', fill: [
            'latch_range_from' => '2000-01-01',
            'latch_range_to' => '2009-12-31',
        ]);

        self::assertSame(4, $this->resultCount($filtered));
    }

    #[Test]
    public function paginationRoundTripsAndKeepsTheFilters(): void
    {
        $page = $this->html($this->getPage('/search'));
        $second = $this->submit($page, '[data-latch-pagination]', press: '2');

        self::assertMatchesRegularExpression('/<ol[^>]*start="11"/', $second);
        self::assertSame(2, substr_count($second, 'data-document-id='));
    }

    #[Test]
    public function sortingRoundTripsAndKeepsTheFilters(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="language"]', toggle: ['language:fr']);
        $sorted = $this->submit($filtered, '[data-latch-sorting]', fill: ['tx_solr[sort]' => 'title asc']);

        self::assertSame(4, $this->resultCount($sorted), 'sorting keeps the filter');
        self::assertSame(['Alpha fr', 'Delta fr', 'Kilo fr', 'Lima fr'], $this->titles($sorted));
    }

    #[Test]
    public function perPageRoundTrips(): void
    {
        $page = $this->submit($this->html($this->getPage('/search')), '[data-latch-perpage]', fill: ['tx_solr[resultsPerPage]' => '25']);

        self::assertSame(12, substr_count($page, 'data-document-id='));
    }

    #[Test]
    public function searchBoxRoundTripsWithAnIndexedWord(): void
    {
        $found = $this->submit($this->html($this->getPage('/search')), '[data-latch-search]', fill: ['tx_solr[q]' => 'kilo']);

        self::assertSame(1, $this->resultCount($found));
    }

    /**
     * Plan H2 through the real stack: in suggest mode a GET deep link with a term the index does not
     * contain must search without it. Extbase reads GET plugin arguments from the routing attribute,
     * so dropping the term from the query params alone would still search for it. The page says
     * what happened, without JavaScript.
     */
    #[Test]
    public function inadmissibleGetQueryIsNotSearchedAndThePageSaysSo(): void
    {
        $html = $this->html($this->getPage('/search?tx_solr%5Bq%5D=zqxjvwnonword'));

        self::assertStringNotContainsString('Searched for', $html);
        self::assertStringNotContainsString('value="zqxjvwnonword"', $html, 'the field does not keep a term that was not searched');
        self::assertStringContainsString('“zqxjvwnonword” is not in this search. Showing results without it.', $html);
        self::assertSame(12, $this->resultCount($html));
    }

    #[Test]
    public function admissibleGetQueryIsSearched(): void
    {
        self::assertSame(1, $this->resultCount($this->html($this->getPage('/search?tx_solr%5Bq%5D=kilo'))));
    }

    #[Test]
    public function legacyFilterLinkIsRedirectedToTheCleanPage(): void
    {
        $response = $this->getPage('/search?tx_solr%5Bfilter%5D%5B0%5D=language%3Afr');

        self::assertSame(302, $response->getStatusCode());
        self::assertStringNotContainsString('filter', $response->getHeaderLine('Location'));
    }
}
