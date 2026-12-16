<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Permalink;

use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Permalink\PermalinkRepository;
use F7Media\SolrStatefulSearch\Tests\Functional\Rendering\AbstractSearchPageTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * In `open` free-text mode (the default): the search runs with whatever
 * was typed, but the URL text publishes only what the index vocabulary admits. Search policy
 * and publication policy are separate.
 */
final class PermalinkOpenModeTest extends AbstractSearchPageTestCase
{
    protected function extraConstants(): string
    {
        return "plugin.tx_solrstatefulsearch.settings.permalinks.enable = 1\nplugin.tx_solrstatefulsearch.settings.freeText.mode = open\n";
    }

    #[Test]
    public function theSearchKeepsTheTermTheUrlTextLeavesOut(): void
    {
        $page = $this->html($this->getPage('/search'));
        $state = '<input type="hidden" name="tx_solr[q]" value="zqxjvwnonword">'
            . '<input type="hidden" name="tx_solr[filter][]" value="language:fr">';
        $withState = (string)preg_replace('/(<form method="post" class="latch-share-form"[^>]*>)/', '$1' . $state, $page);

        $location = $this->postForm($withState, '[data-latch-share]')->getHeaderLine('Location');
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $permalink = $this->get(PermalinkRepository::class)->findByStateHash(
            (string)$this->getConnectionPool()->getConnectionForTable(PermalinkRepository::TABLE)->select(['state_hash'], PermalinkRepository::TABLE, [])->fetchOne(),
        );

        self::assertNotNull($permalink);
        self::assertSame('fr-' . $permalink->key, $query['latch_p'] ?? null, 'the typed word is not in the index, so it is not in the URL');

        $opened = $this->getPage((string)parse_url($location, PHP_URL_PATH) . '?' . parse_url($location, PHP_URL_QUERY));

        self::assertSame(200, $opened->getStatusCode());
        self::assertSame('', $opened->getHeaderLine(Protocol::HEADER_FREE_TEXT), 'open mode: the term is searched, not dropped');
        self::assertSame(0, $this->resultCount((string)$opened->getBody()), 'no document matches the typed word');
    }
}
