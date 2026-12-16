<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use PHPUnit\Framework\Attributes\Test;

/**
 * With `settings.freeText.noindex = 0` a GET with a query carries no robots header.
 */
final class FreeTextNoindexDisabledTest extends AbstractSearchPageTestCase
{
    protected function extraConstants(): string
    {
        return "plugin.tx_solrstatefulsearch.settings.freeText.noindex = 0\n";
    }

    #[Test]
    public function aGetWithAQueryIsNotMarked(): void
    {
        self::assertFalse($this->getPage('/search?tx_solr%5Bq%5D=paris')->hasHeader('X-Robots-Tag'));
    }
}
