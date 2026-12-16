<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Middleware;

use F7Media\SolrStatefulSearch\Event\SearchArgumentsStrippedEvent;
use F7Media\SolrStatefulSearch\Event\StripReason;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\QueryArguments;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Drops `tx_solr` values whose shape EXT:solr's SearchController cannot take, on every page.
 *
 * In: any request with `tx_solr` in the query string or the body.
 *
 * Out: the request without values of the wrong shape — an array where a string belongs
 * (`tx_solr[q][]=x`), a nested `filter` entry, a non-scalar page number — as decided by
 * {@see SearchStateCanonicalizer::sanitize()}. The response says `X-Latch-Legacy-Arguments:
 * malformed`, and {@see SearchArgumentsStrippedEvent} carries the keys. Runs after the legacy
 * argument guard, whose redirect is the cheaper answer where it applies.
 *
 * @see Documentation/Developer/Architecture.rst, section "The argument shape guard"
 * @internal
 */
final readonly class ArgumentShapeGuardMiddleware implements MiddlewareInterface
{
    public function __construct(
        private SearchStateCanonicalizer $canonicalizer,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $arguments = SearchArguments::fromRequest($request);
        $dropped = [];

        if ($arguments->bodyArguments !== null) {
            [$clean, $droppedFromBody] = $this->canonicalizer->sanitize($arguments->bodyArguments);
            if ($droppedFromBody !== []) {
                $request = QueryArguments::withBodySearchState($request, $clean);
                $dropped = $droppedFromBody;
            }
        }

        if ($arguments->queryArguments !== null) {
            [$clean, $droppedFromQuery] = $this->canonicalizer->sanitize($arguments->queryArguments);
            if ($droppedFromQuery !== []) {
                $request = QueryArguments::withSearchState($request, $clean);
                $dropped = array_values(array_unique([...$dropped, ...$droppedFromQuery]));
            }
        }

        if ($dropped === []) {
            return $handler->handle($request);
        }

        $this->eventDispatcher->dispatch(new SearchArgumentsStrippedEvent($request, $dropped, StripReason::Malformed));

        return $handler->handle($request)->withHeader(Protocol::HEADER_LEGACY_ARGUMENTS, Protocol::LEGACY_MALFORMED);
    }
}
