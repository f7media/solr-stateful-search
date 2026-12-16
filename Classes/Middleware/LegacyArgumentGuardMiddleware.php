<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Middleware;

use F7Media\SolrStatefulSearch\Configuration\SearchSettings;
use F7Media\SolrStatefulSearch\Event\ModifyAllowedQueryArgumentsEvent;
use F7Media\SolrStatefulSearch\Event\SearchArgumentsStrippedEvent;
use F7Media\SolrStatefulSearch\Event\StripReason;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\QueryArguments;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Closes the legacy `tx_solr` URL grammar on pages where `settings.legacyArguments.guard` is on.
 *
 * GET: keeps the `tx_solr` keys in {@see Protocol::GET_ARGUMENTS} plus what
 * {@see ModifyAllowedQueryArgumentsEvent} adds; strips the rest and redirects to the cleaned URL
 * (`X-Latch-Legacy-Arguments: stripped`).
 *
 * State POST: the body is reduced to {@see Protocol::POST_ARGUMENTS}. With `tx_solr` also in the
 * query string: 403 (`refused`). {@see SearchArgumentsStrippedEvent} reports every stripped key.
 *
 * @see Documentation/Developer/Architecture.rst, section "The legacy argument guard"
 * @internal
 */
final readonly class LegacyArgumentGuardMiddleware implements MiddlewareInterface
{
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $arguments = SearchArguments::fromRequest($request);

        // The overwhelming majority of requests leave here, before any TypoScript is touched.
        if (!$arguments->hasQueryArguments() && !$arguments->isStatePost()) {
            return $handler->handle($request);
        }

        $settings = SearchSettings::fromRequest($request);

        if (!$settings->guardEnabled) {
            return $handler->handle($request);
        }

        if ($arguments->isStatePost()) {
            return $this->guardStatePost($request, $handler, $arguments);
        }

        return $this->guardQuery($request, $handler, $arguments, $settings);
    }

    private function guardStatePost(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        SearchArguments $arguments,
    ): ResponseInterface {
        if ($arguments->hasQueryArguments()) {
            return $this->refuse();
        }

        return $handler->handle($this->reduceBody($request, $arguments));
    }

    private function guardQuery(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
        SearchArguments $arguments,
        SearchSettings $settings,
    ): ResponseInterface {
        $event = new ModifyAllowedQueryArgumentsEvent($request, Protocol::GET_ARGUMENTS);
        $this->eventDispatcher->dispatch($event);
        $allowed = $event->getAllowedArguments();

        [$kept, $stripped] = $this->partition($arguments->queryArguments ?? [], $allowed);

        // Allowed keys must also be plain strings: `tx_solr[q][]=…` is not a query.
        foreach ($kept as $key => $value) {
            if (!is_string($value)) {
                unset($kept[$key]);
                $stripped[] = (string)$key;
            }
        }

        if ($stripped === []) {
            return $handler->handle($request);
        }

        $this->eventDispatcher->dispatch(new SearchArgumentsStrippedEvent($request, $stripped, StripReason::Legacy));

        $queryParams = QueryArguments::querySetting($request->getQueryParams(), $kept);

        return $this->responseFactory->createResponse($settings->redirectStatus)
            ->withHeader('Location', (string)$request->getUri()->withQuery(http_build_query($queryParams)))
            ->withHeader(Protocol::HEADER_LEGACY_ARGUMENTS, Protocol::LEGACY_STRIPPED);
    }

    private function reduceBody(ServerRequestInterface $request, SearchArguments $arguments): ServerRequestInterface
    {
        [$kept, $stripped] = $this->partition($arguments->bodyArguments ?? [], Protocol::POST_ARGUMENTS);

        if ($stripped === []) {
            return $request;
        }

        $this->eventDispatcher->dispatch(new SearchArgumentsStrippedEvent($request, $stripped, StripReason::Legacy));

        return QueryArguments::withBodySearchState($request, $kept);
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @param list<string> $allowed
     * @return array{0: array<array-key, mixed>, 1: list<string>} Kept arguments, stripped keys.
     */
    private function partition(array $arguments, array $allowed): array
    {
        $kept = [];
        $stripped = [];

        foreach ($arguments as $key => $value) {
            if (in_array((string)$key, $allowed, true)) {
                $kept[$key] = $value;
            } else {
                $stripped[] = (string)$key;
            }
        }

        return [$kept, $stripped];
    }

    private function refuse(): ResponseInterface
    {
        return $this->responseFactory->createResponse(403)
            ->withHeader(Protocol::HEADER_LEGACY_ARGUMENTS, Protocol::LEGACY_REFUSED);
    }
}
