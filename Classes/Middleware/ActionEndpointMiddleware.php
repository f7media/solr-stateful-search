<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Middleware;

use F7Media\SolrStatefulSearch\Endpoint\PermalinkHandler;
use F7Media\SolrStatefulSearch\Endpoint\SuggestHandler;
use F7Media\SolrStatefulSearch\Event\BeforeSearchRequestIsHandledEvent;
use F7Media\SolrStatefulSearch\Http\JsonResponse;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\Security\FetchMetadataCheck;
use F7Media\SolrStatefulSearch\Security\FetchSite;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;

/**
 * Entry point for every search request this extension handles: the endpoint actions on the search
 * page URL, the state POSTs of its forms, and GETs that cost a search.
 *
 * In: a POST with `X-Latch-Action` (`search-html`, `suggest`, `permalink`), a state POST, or a GET
 * carrying `tx_solr` or a permalink. Everything else passes through untouched.
 *
 * Out: an action needs same-origin fetch metadata ({@see FetchMetadataCheck}), a state POST is
 * refused only on cross-origin evidence. Then {@see BeforeSearchRequestIsHandledEvent} may answer
 * instead; otherwise `suggest` and `permalink` are answered by {@see SuggestHandler} and
 * {@see PermalinkHandler}, the rest goes on down the stack. Errors are JSON (`Protocol::ERROR_*`).
 *
 * @see Documentation/Developer/Architecture.rst, section "The action endpoint"
 * @internal
 */
final readonly class ActionEndpointMiddleware implements MiddlewareInterface
{
    private const array ACTIONS = [Protocol::ACTION_SEARCH_HTML, Protocol::ACTION_SUGGEST, Protocol::ACTION_PERMALINK];

    public function __construct(
        private SuggestHandler $suggestHandler,
        private PermalinkHandler $permalinkHandler,
        private EventDispatcherInterface $eventDispatcher,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private FetchMetadataCheck $fetchMetadata,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return $this->handleGet($request, $handler);
        }

        $action = $request->getHeaderLine(Protocol::ACTION_HEADER);

        if ($action === '') {
            return $this->handleFormPost($request, $handler);
        }

        if (!in_array($action, self::ACTIONS, true)) {
            return $this->error(400, Protocol::ERROR_UNKNOWN_ACTION);
        }

        if (!$this->hasTypoScriptSetup($request)) {
            return $this->error(404, Protocol::ERROR_NOT_A_SEARCH_PAGE);
        }

        if ($this->fetchMetadata->evaluate($request) !== FetchSite::SameOrigin) {
            return $this->error(403, Protocol::ERROR_CROSS_ORIGIN);
        }

        $refusal = $this->admission($request, $action);
        if ($refusal !== null) {
            return $refusal;
        }

        return match ($action) {
            Protocol::ACTION_SUGGEST => $this->suggestHandler->suggest($request),
            Protocol::ACTION_PERMALINK => $this->permalinkHandler->mintJson($request),
            default => $handler->handle($request),
        };
    }

    private function handleGet(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $arguments = SearchArguments::fromRequest($request);
        if (!$arguments->isGetOrHead) {
            return $handler->handle($request);
        }

        $action = match (true) {
            $arguments->permalinkSlug !== '' => Protocol::ACTION_PERMALINK_GET,
            $arguments->hasQueryArguments() => Protocol::ACTION_SEARCH_GET,
            default => null,
        };

        if ($action === null) {
            return $handler->handle($request);
        }

        return $this->admission($request, $action) ?? $handler->handle($request);
    }

    private function handleFormPost(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!SearchArguments::fromRequest($request)->isStatePost()) {
            return $handler->handle($request);
        }

        if ($this->fetchMetadata->evaluate($request) === FetchSite::CrossOrigin) {
            return $this->responseFactory->createResponse(403);
        }

        $refusal = $this->admission($request, null);
        if ($refusal !== null) {
            return $refusal;
        }

        $body = $request->getParsedBody();
        if (is_array($body) && ($body[Protocol::ACTION_FIELD] ?? null) === Protocol::ACTION_PERMALINK) {
            return $this->permalinkHandler->mintRedirect($request);
        }

        return $handler->handle($request);
    }

    private function admission(ServerRequestInterface $request, ?string $action): ?ResponseInterface
    {
        $event = new BeforeSearchRequestIsHandledEvent($request, $action);
        $this->eventDispatcher->dispatch($event);

        return $event->getResponse();
    }

    private function hasTypoScriptSetup(ServerRequestInterface $request): bool
    {
        $frontendTypoScript = $request->getAttribute('frontend.typoscript');

        return $frontendTypoScript instanceof FrontendTypoScript && $frontendTypoScript->hasSetup();
    }

    private function error(int $status, string $code): ResponseInterface
    {
        return JsonResponse::error($this->responseFactory, $this->streamFactory, $status, $code);
    }
}
