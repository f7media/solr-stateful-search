<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Endpoint;

use F7Media\SolrStatefulSearch\Configuration\SearchSettings;
use F7Media\SolrStatefulSearch\Exception\PermalinkTooLargeException;
use F7Media\SolrStatefulSearch\Http\JsonResponse;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\Permalink\PermalinkMinter;
use F7Media\SolrStatefulSearch\Permalink\PermalinkUriBuilder;
use F7Media\SolrStatefulSearch\Search\PluginConfigurationFactory;
use F7Media\SolrStatefulSearch\Search\PluginRecordFinder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Mints a permalink for the search state a form posts.
 *
 * A permalink is made for the routed site, page and language, and for the posted plugin when it
 * is a results plugin on that page. The posted state itself is the visitor's to choose — sharing
 * is the point — and is reduced to what a permalink keeps.
 *
 * Opt-in (`settings.permalinks.enable`): every distinct state is a database row, so a site turns
 * minting on deliberately, and old rows are removed by `solr-stateful-search:permalink:gc`.
 *
 * Answers the client with JSON (`{key, url}`); a form posted without JavaScript gets a redirect
 * to the permalink itself, whose address is the shareable result.
 *
 * @internal Not final only because tests replace it with a double.
 */
class PermalinkHandler
{
    public function __construct(
        private readonly PluginRecordFinder $pluginRecordFinder,
        private readonly PermalinkMinter $minter,
        private readonly PermalinkUriBuilder $uriBuilder,
        private readonly PluginConfigurationFactory $configurationFactory,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
    ) {
    }

    /**
     * For the client: answers `{key, url}`, errors as `{error}`.
     */
    public function mintJson(ServerRequestInterface $request): ResponseInterface
    {
        return $this->mint($request, false);
    }

    /**
     * For a form posted without JavaScript: a 303 to the permalink, errors as a bare status.
     */
    public function mintRedirect(ServerRequestInterface $request): ResponseInterface
    {
        return $this->mint($request, true);
    }

    private function mint(ServerRequestInterface $request, bool $viaForm): ResponseInterface
    {
        if (!SearchSettings::fromRequest($request)->permalinksEnabled) {
            return $this->error(404, Protocol::ERROR_PERMALINKS_DISABLED, $viaForm);
        }

        $arguments = SearchArguments::fromRequest($request);
        $pluginId = $this->pluginRecordFinder->verifiedOnPage($arguments->postedPluginId ?? 0, $arguments->pageId);

        try {
            $permalink = $this->minter->mint(
                $arguments->siteIdentifier,
                $arguments->pageId,
                $arguments->languageId,
                $pluginId,
                $arguments->bodyArguments ?? [],
                $this->sortingOptions($request, $arguments->pageId, $pluginId),
            );
        } catch (PermalinkTooLargeException) {
            return $this->error(413, Protocol::ERROR_STATE_TOO_LARGE, $viaForm);
        }
        $url = $this->uriBuilder->build($permalink, $request);

        if ($viaForm) {
            return $this->responseFactory->createResponse(303)->withHeader('Location', $url);
        }

        return JsonResponse::create($this->responseFactory, $this->streamFactory, ['key' => $permalink->key, 'url' => $url]);
    }

    /**
     * @return list<string>
     */
    private function sortingOptions(ServerRequestInterface $request, int $pageId, int $pluginId): array
    {
        try {
            $options = $this->configurationFactory->forPlugin($request, $pageId, $pluginId)->getSearchSortingOptionsConfiguration();
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (int|string $key): string => rtrim((string)$key, '.'), array_keys($options));
    }

    private function error(int $status, string $code, bool $viaForm): ResponseInterface
    {
        return $viaForm
            ? $this->responseFactory->createResponse($status)->withHeader('Cache-Control', 'no-store')
            : JsonResponse::error($this->responseFactory, $this->streamFactory, $status, $code);
    }
}
