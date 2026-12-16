<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Rendering;

use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Tests\Functional\Support\SolrSite;
use PHPUnit\Framework\Attributes\Test;

/**
 * EXT:solr's facet route enhancer on a guarded page: a facet in the path or as a masked query
 * parameter is redirected once to the plain search page, like any other legacy filter URL.
 */
final class FacetRouteEnhancerTest extends AbstractSearchPageTestCase
{
    protected array $configurationToUseInTestInstance = [
        'SYS' => ['encryptionKey' => SolrSite::ENCRYPTION_KEY],
        'EXTENSIONS' => ['solr' => ['enableRouteEnhancer' => '1']],
    ];

    protected function extraSiteConfiguration(): array
    {
        return [
            'routeEnhancers' => [
                'SolrFacets' => [
                    'type' => 'SolrFacetMaskAndCombineEnhancer',
                    'limitToPages' => [2],
                    'extensionKey' => 'tx_solr',
                    'solr' => ['query' => ['mask' => true, 'map' => ['subjects' => 'subjects']]],
                    'routePath' => '/{language}',
                    '_arguments' => ['language' => 'filter-language'],
                    'requirements' => ['language' => '.*'],
                ],
            ],
        ];
    }

    #[Test]
    public function aFacetInThePathIsRedirectedOnceToThePlainPage(): void
    {
        $this->assertRedirectsOnceToThePlainPage('/search/fr');
    }

    #[Test]
    public function aMaskedFacetParameterIsRedirectedOnceToThePlainPage(): void
    {
        $this->assertRedirectsOnceToThePlainPage('/search?subjects=Fiction');
    }

    private function assertRedirectsOnceToThePlainPage(string $path): void
    {
        $response = $this->getPage($path);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('https://roundtrip.example/search', $response->getHeaderLine('Location'));
        self::assertSame(Protocol::LEGACY_STRIPPED, $response->getHeaderLine(Protocol::HEADER_LEGACY_ARGUMENTS));
        self::assertSame(200, $this->getPage('/search')->getStatusCode());
    }
}
