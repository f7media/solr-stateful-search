<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use PHPUnit\Framework\Attributes\Test;

/**
 * With EXT:solr's `search.keepExistingParametersForNewSearches` on, the results page's search
 * form carries the active filters into a new query.
 */
final class KeepFiltersForNewSearchesTest extends AbstractSearchPageTestCase
{
    protected function extraSetup(): string
    {
        return "plugin.tx_solr.search.keepExistingParametersForNewSearches = 1\n";
    }

    #[Test]
    public function aNewQueryKeepsTheFilters(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="language"]', toggle: ['language:fr']);
        $searched = $this->submit($filtered, '[data-latch-search]', fill: ['tx_solr[q]' => '*']);

        self::assertSame(4, $this->resultCount($searched));
        self::assertStringContainsString('data-latch-remove="language:fr"', $searched);
    }
}
