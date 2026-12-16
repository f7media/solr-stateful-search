<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Event;

use Psr\EventDispatcher\StoppableEventInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatched before this extension handles a search request: a state POST from one of its
 * forms, an endpoint action (`search-html`, `suggest`, `permalink`), or a GET that costs a search
 * — a `tx_solr` deep link (`search-get`) or a permalink (`permalink-get`). Runs before the result
 * cache, so a refusal also applies to requests the cache could have answered.
 *
 * The extension point for admission control. A listener that decides the request must not
 * proceed — a rate limiter, a bot challenge, a firewall verdict — sets a response, and that
 * response is returned as-is. Setting a response stops propagation.
 *
 * `$action` is the requested endpoint action, one of the two GET values, or null for a plain
 * form POST ({@see \F7Media\SolrStatefulSearch\Http\Protocol}).
 */
final class BeforeSearchRequestIsHandledEvent implements StoppableEventInterface
{
    private ?ResponseInterface $response = null;

    public function __construct(
        public readonly ServerRequestInterface $request,
        public readonly ?string $action,
    ) {
    }

    public function setResponse(ResponseInterface $response): void
    {
        $this->response = $response;
    }

    public function getResponse(): ?ResponseInterface
    {
        return $this->response;
    }

    public function isPropagationStopped(): bool
    {
        return $this->response !== null;
    }
}
