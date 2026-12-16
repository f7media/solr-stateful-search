<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Support;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;

/**
 * Builds the PSR-7 requests and TYPO3 routing objects the security and middleware unit tests
 * need, so every test file composes them from the same small set of building blocks instead of
 * re-deriving the TYPO3 object graph.
 */
trait RequestFactoryTrait
{
    /**
     * A bare request with no TYPO3 routing attributes — the "before prepare-tsfe-rendering"
     * shape several classes under test must degrade gracefully on.
     */
    protected function bareRequest(string $method = 'GET', string $uri = 'https://example.test/search'): ServerRequestInterface
    {
        return new ServerRequest($uri, $method);
    }

    /**
     * A fully routed request: site, language, routing and frontend.typoscript attributes set, as
     * they are after `typo3/cms-frontend/prepare-tsfe-rendering` — the shape this extension's
     * middlewares run in.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed>|null $parsedBody
     * @param array<string, string> $headers
     * @param array<string, mixed> $typoScriptSetup Full `getSetupArray()` return value; use
     *        {@see self::searchSettingsSetup()} to build the `plugin.tx_solrstatefulsearch.` shape.
     */
    protected function routedRequest(
        string $method = 'GET',
        string $uri = 'https://example.test/search',
        array $query = [],
        ?array $parsedBody = null,
        array $headers = [],
        string $siteIdentifier = 'main',
        int $pageId = 1,
        string $pageType = '0',
        int $languageId = 0,
        array $typoScriptSetup = [],
    ): ServerRequestInterface {
        $serverParams = ['HTTP_HOST' => 'example.test', 'HTTPS' => str_starts_with($uri, 'https:') ? 'on' : '', 'SCRIPT_NAME' => '/index.php'];

        $request = new ServerRequest($uri, $method, 'php://input', $headers, $serverParams);
        $request = $request->withQueryParams($query);

        if ($parsedBody !== null) {
            $request = $request->withParsedBody($parsedBody);
        }

        $request = $request
            ->withAttribute('site', $this->site($siteIdentifier))
            ->withAttribute('language', $this->siteLanguage($languageId))
            ->withAttribute('routing', new PageArguments($pageId, $pageType, []))
            ->withAttribute('frontend.typoscript', $this->frontendTypoScript($typoScriptSetup))
            ->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));

        return $request;
    }

    protected function site(string $identifier = 'main', int $rootPageId = 1): Site
    {
        return new Site($identifier, $rootPageId, ['base' => 'https://example.test/']);
    }

    protected function siteLanguage(int $languageId = 0, string $locale = 'en_US.UTF-8'): SiteLanguage
    {
        return new SiteLanguage($languageId, $locale, new Uri('https://example.test/'), []);
    }

    /**
     * @param array<string, mixed> $setupArray
     */
    protected function frontendTypoScript(array $setupArray): FrontendTypoScript
    {
        $frontendTypoScript = new FrontendTypoScript(new RootNode(), [], [], []);
        // Both, as the core sets them together after a render: `hasSetup()` looks at the tree,
        // `getSetupArray()` at the array. A tree alone is the "page served from cache" shape.
        $frontendTypoScript->setSetupTree(new RootNode());
        $frontendTypoScript->setSetupArray($setupArray);

        return $frontendTypoScript;
    }

    /**
     * The `plugin.tx_solrstatefulsearch.settings.` TypoScript array {@see \F7Media\SolrStatefulSearch\Configuration\SearchSettings}
     * reads, with sane defaults, wrapped in a full setup array ready for {@see self::frontendTypoScript()}.
     *
     * @param array<string, mixed> $overrides Merged into `settings.` (e.g. `['legacyArguments.' => ['guard' => '1']]`).
     * @return array<string, mixed>
     */
    protected function searchSettingsSetup(array $overrides = []): array
    {
        return [
            'plugin.' => [
                'tx_solrstatefulsearch.' => [
                    'settings.' => $overrides,
                ],
            ],
        ];
    }
}
