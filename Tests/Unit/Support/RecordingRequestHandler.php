<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\Response;

/**
 * A stub `$handler` at the end of a middleware chain. Records every request it receives (the
 * last one, and the full list for middlewares that could call it more than once) and returns a
 * configurable response, defaulting to a plain 200 text/html body so "was the request handled"
 * assertions have something to check without the test wiring its own response every time.
 */
class RecordingRequestHandler implements RequestHandlerInterface
{
    /**
     * @var list<ServerRequestInterface>
     */
    private array $requests = [];

    public function __construct(
        private ResponseInterface $response = new Response(),
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return $this->response;
    }

    public function wasCalled(): bool
    {
        return $this->requests !== [];
    }

    public function callCount(): int
    {
        return count($this->requests);
    }

    public function lastRequest(): ?ServerRequestInterface
    {
        return $this->requests === [] ? null : $this->requests[count($this->requests) - 1];
    }

    public function setResponse(ResponseInterface $response): void
    {
        $this->response = $response;
    }
}
