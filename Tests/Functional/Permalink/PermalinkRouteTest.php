<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Permalink;

use F7Media\SolrStatefulSearch\Tests\Functional\Rendering\AbstractSearchPageTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The documented route enhancer: `/search/s/<text>-<key>` without a cHash (the variable is
 * `static`), resolving to the state; a wrong text is redirected once to the canonical path, a
 * bare key to its speaking form, and an unknown key still degrades to the plain search page.
 */
final class PermalinkRouteTest extends AbstractSearchPageTestCase
{
    protected function extraConstants(): string
    {
        return "plugin.tx_solrstatefulsearch.settings.permalinks.enable = 1\n";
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
    public function thePermalinkIsAPathWithoutACHash(): void
    {
        $location = $this->mintFrenchState();

        self::assertMatchesRegularExpression('#^https://roundtrip\.example/search/s/fr-[0-9a-z]{6}$#', $location);

        $response = $this->getPage($this->pathOf($location));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(4, $this->resultCount((string)$response->getBody()));
        self::assertStringContainsString('data-latch-remove="language:fr"', (string)$response->getBody());
    }

    #[Test]
    public function aWrongTextIsRedirectedOnceToTheCanonicalPath(): void
    {
        $location = $this->mintFrenchState();
        $key = substr($location, -6);

        $edited = $this->getPage('/search/s/f7-is-great-' . $key);
        $bare = $this->getPage('/search/s/' . $key);

        self::assertSame(301, $edited->getStatusCode());
        self::assertSame($location, $edited->getHeaderLine('Location'));
        self::assertSame(301, $bare->getStatusCode());
        self::assertSame($location, $bare->getHeaderLine('Location'));
        self::assertSame(200, $this->getPage($this->pathOf($location))->getStatusCode(), 'the canonical path itself is not redirected');
    }

    #[Test]
    public function anUnknownKeyDegradesToThePlainSearchPage(): void
    {
        $response = $this->getPage('/search/s/typo3-blog-2025-zzzzzz');

        self::assertSame(303, $response->getStatusCode());
        self::assertStringEndsWith('/search', $response->getHeaderLine('Location'));
    }

    private function mintFrenchState(): string
    {
        $filtered = $this->submit($this->html($this->getPage('/search')), '[data-latch-facet="language"]', toggle: ['language:fr']);
        $response = $this->postForm($filtered, '[data-latch-share]');

        self::assertSame(303, $response->getStatusCode(), 'minting answered ' . $response->getStatusCode());

        return $response->getHeaderLine('Location');
    }

    private function pathOf(string $url): string
    {
        return (string)parse_url($url, PHP_URL_PATH);
    }
}
