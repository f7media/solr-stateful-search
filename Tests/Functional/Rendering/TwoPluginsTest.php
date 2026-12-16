<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use PHPUnit\Framework\Attributes\Test;

/**
 * Two results plugins on one page must each get their own plugin id and state.
 * The memo keyed by `spl_object_id()` could hand the second plugin the first one's, because PHP
 * reuses the id of a freed result set.
 */
final class TwoPluginsTest extends AbstractSearchPageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->getConnectionPool()->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 2,
            'pid' => 2,
            'CType' => 'solr_pi_results',
            'colPos' => 0,
            'header' => 'Second search',
            'sorting' => 512,
        ]);
    }

    #[Test]
    public function eachPluginRendersItsOwnRootAndPluginId(): void
    {
        $html = $this->html($this->getPage('/search'));

        preg_match_all('/data-latch-root="(\d+)"/', $html, $roots);
        self::assertSame(['1', '2'], $roots[1], 'two roots, one per plugin instance');

        preg_match_all('/name="latch_plugin" value="(\d+)"/', $html, $plugins);
        $pluginIds = array_map(intval(...), array_unique($plugins[1]));
        sort($pluginIds);

        self::assertSame([1, 2], $pluginIds, 'every form posts the id of the plugin that rendered it');
        self::assertSame(2, substr_count($html, 'Found 12 results'), 'both plugins render the whole fixture');
    }
}
