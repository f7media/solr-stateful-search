<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use F7Media\SolrStatefulSearch\Permalink\PermalinkMinter;
use F7Media\SolrStatefulSearch\Permalink\PermalinkUriBuilder;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\ServerRequest;

/**
 * `settings.freeText.noindex` (constant default 1): a GET with a query is `noindex, follow`, the
 * plain page and an opened permalink are not.
 */
final class FreeTextNoindexTest extends AbstractSearchPageTestCase
{
    protected function extraConstants(): string
    {
        return "plugin.tx_solrstatefulsearch.settings.permalinks.enable = 1\n";
    }

    #[Test]
    public function aGetWithAQueryIsNoindex(): void
    {
        $response = $this->getPage('/search?tx_solr%5Bq%5D=paris');

        self::assertSame('noindex, follow', $response->getHeaderLine('X-Robots-Tag'));
    }

    #[Test]
    public function thePlainPageIsNotMarked(): void
    {
        self::assertFalse($this->getPage('/search')->hasHeader('X-Robots-Tag'));
    }

    #[Test]
    public function anOpenedPermalinkWhoseStateHoldsAQueryIsNotMarked(): void
    {
        $permalink = $this->get(PermalinkMinter::class)->mint(self::SITE, 2, 0, 1, ['q' => 'paris']);
        $url = $this->get(PermalinkUriBuilder::class)->build($permalink, new ServerRequest('https://roundtrip.example/search'));

        $response = $this->getPage((string)parse_url($url, PHP_URL_PATH) . '?' . (string)parse_url($url, PHP_URL_QUERY));

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader('X-Robots-Tag'));
    }
}
