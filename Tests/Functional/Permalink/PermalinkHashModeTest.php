<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Permalink;

use F7Media\SolrStatefulSearch\Tests\Functional\Rendering\AbstractSearchPageTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * `settings.permalinks.slug = hash`: the slug is the key alone, and a speaking slug someone
 * shared before the switch is redirected once to the bare key.
 */
final class PermalinkHashModeTest extends AbstractSearchPageTestCase
{
    protected function extraConstants(): string
    {
        return "plugin.tx_solrstatefulsearch.settings.permalinks.enable = 1\n"
            . "plugin.tx_solrstatefulsearch.settings.permalinks.slug = hash\n";
    }

    protected function extraSiteConfiguration(): array
    {
        return [
            'routeEnhancers' => [
                'SolrStatefulSearchPermalink' => [
                    'type' => 'Simple',
                    'limitToPages' => [2],
                    'routePath' => '/s/{permalink}',
                    'requirements' => ['permalink' => '[a-z0-9-]{6,80}'],
                    'static' => ['permalink' => true],
                    '_arguments' => ['permalink' => 'latch_p'],
                ],
            ],
        ];
    }

    #[Test]
    public function theSlugIsTheKeyAloneAndASpeakingSlugIsRedirectedToIt(): void
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="language"]', toggle: ['language:fr']);
        $location = $this->postForm($filtered, '[data-latch-share]')->getHeaderLine('Location');

        self::assertMatchesRegularExpression('#^https://roundtrip\.example/search/s/[0-9a-z]{6}$#', $location);
        self::assertSame(200, $this->getPage((string)parse_url($location, PHP_URL_PATH))->getStatusCode());

        $speaking = $this->getPage('/search/s/fr-' . substr($location, -6));

        self::assertSame(301, $speaking->getStatusCode());
        self::assertSame($location, $speaking->getHeaderLine('Location'));
    }
}
