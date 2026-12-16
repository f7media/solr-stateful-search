<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use PHPUnit\Framework\Attributes\Test;

/**
 * Under a renamed EXT:solr plugin namespace every middleware, the cache
 * key and the permalinks read an empty state, and every filter combination of the page shares one
 * cache entry. The search page refuses to render under any namespace but `tx_solr`.
 */
final class PluginNamespaceTest extends AbstractSearchPageTestCase
{
    protected function extraSetup(): string
    {
        return "\nplugin.tx_solr.view.pluginNamespace = tx_custom\n";
    }

    #[Test]
    public function aRenamedPluginNamespaceRefusesToRender(): void
    {
        try {
            $response = $this->getPage('/search');
        } catch (\Throwable $exception) {
            self::assertStringContainsString('pluginNamespace is "tx_custom"', $exception->getMessage());

            return;
        }

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('pluginNamespace is &quot;tx_custom&quot;', (string)$response->getBody());
    }
}
