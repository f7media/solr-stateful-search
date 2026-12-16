<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Middleware;

use F7Media\SolrStatefulSearch\Event\SearchArgumentsStrippedEvent;
use F7Media\SolrStatefulSearch\Event\StripReason;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Middleware\ArgumentShapeGuardMiddleware;
use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingEventDispatcher;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingRequestHandler;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Routing\PageArguments;

/**
 * `tx_solr` values of a shape EXT:solr's controller throws on reached it
 * through the guard (keys allowed, shape unchecked) and on guard-off pages untouched.
 */
final class ArgumentShapeGuardMiddlewareTest extends TestCase
{
    use RequestFactoryTrait;

    private RecordingEventDispatcher $eventDispatcher;

    protected function setUp(): void
    {
        $this->eventDispatcher = new RecordingEventDispatcher();
    }

    private function subject(): ArgumentShapeGuardMiddleware
    {
        return new ArgumentShapeGuardMiddleware(new SearchStateCanonicalizer(), $this->eventDispatcher);
    }

    #[Test]
    public function requestsWithoutTxSolrPassThroughUntouched(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: ['other' => ['x' => ['y']]]);

        $this->subject()->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
        self::assertFalse($this->eventDispatcher->wasDispatched(SearchArgumentsStrippedEvent::class));
    }

    #[Test]
    public function wellFormedArgumentsPassThroughUntouched(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'tx_solr' => ['q' => 'x', 'filter' => ['a:1', 'b:2'], 'page' => '2', 'sort' => 'title asc', 'resultsPerPage' => 10],
            Protocol::PLUGIN_FIELD => '12',
        ]);

        $response = $this->subject()->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
        self::assertFalse($response->hasHeader(Protocol::HEADER_LEGACY_ARGUMENTS));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: list<string>}>
     */
    public static function malformedBodies(): array
    {
        return [
            'q as array' => [['q' => ['x'], 'filter' => ['a:1']], ['filter' => ['a:1']], ['q']],
            'sort as array' => [['sort' => ['title asc']], [], ['sort']],
            'page as array' => [['page' => ['2']], [], ['page']],
            'resultsPerPage as array' => [['resultsPerPage' => [10]], [], ['resultsPerPage']],
            'nested filter entry' => [['filter' => [['a:1'], 'b:2']], ['filter' => ['b:2']], ['filter']],
            'filter as scalar' => [['filter' => 'a:1'], [], ['filter']],
            'several at once' => [['q' => ['x'], 'filter' => [['a:1']]], ['filter' => []], ['q', 'filter']],
        ];
    }

    /**
     * @param array<string, mixed> $posted
     * @param array<string, mixed> $forwarded
     * @param list<string> $dropped
     */
    #[Test]
    #[DataProvider('malformedBodies')]
    public function malformedBodyValuesAreDroppedBeforeTheHandler(array $posted, array $forwarded, array $dropped): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => $posted, Protocol::PLUGIN_FIELD => '12']);

        $response = $this->subject()->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame($forwarded, $body['tx_solr']);
        self::assertSame('12', $body[Protocol::PLUGIN_FIELD], 'the rest of the body is untouched');
        self::assertSame('malformed', $response->getHeaderLine(Protocol::HEADER_LEGACY_ARGUMENTS));

        $events = $this->eventDispatcher->eventsOf(SearchArgumentsStrippedEvent::class);
        self::assertCount(1, $events);
        /** @var SearchArgumentsStrippedEvent $event */
        $event = $events[0];
        self::assertSame($dropped, $event->strippedArguments);
        self::assertSame(StripReason::Malformed, $event->reason);
    }

    /**
     * Guard off, a GET: the vendor reads the query from the routing attribute, so both it and the
     * query params must lose the malformed value.
     */
    #[Test]
    public function malformedQueryValuesAreDroppedFromQueryParamsAndRouting(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => ['x'], 'filter' => ['a:1']], 'utm_source' => 'kept']);

        $response = $this->subject()->process($request, $handler);

        $forwarded = $handler->lastRequest();
        self::assertNotNull($forwarded);
        self::assertSame(['tx_solr' => ['filter' => ['a:1']], 'utm_source' => 'kept'], $forwarded->getQueryParams());
        $routing = $forwarded->getAttribute('routing');
        self::assertInstanceOf(PageArguments::class, $routing);
        self::assertSame(['filter' => ['a:1']], $routing->get('tx_solr'));
        self::assertSame('malformed', $response->getHeaderLine(Protocol::HEADER_LEGACY_ARGUMENTS));
    }

    #[Test]
    public function aQueryLeftWithoutArgumentsLosesTheNamespaceEntirely(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => ['x']]]);

        $this->subject()->process($request, $handler);

        self::assertSame([], $handler->lastRequest()?->getQueryParams());
    }

    #[Test]
    public function queryAndBodyAreBothSanitisedAndTheDroppedKeysMerged(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            query: ['tx_solr' => ['q' => ['x']]],
            parsedBody: ['tx_solr' => ['q' => ['y'], 'sort' => ['z']]],
        );

        $this->subject()->process($request, $handler);

        $events = $this->eventDispatcher->eventsOf(SearchArgumentsStrippedEvent::class);
        self::assertCount(1, $events);
        /** @var SearchArgumentsStrippedEvent $event */
        $event = $events[0];
        self::assertSame(['q', 'sort'], $event->strippedArguments);
        self::assertSame(StripReason::Malformed, $event->reason);
    }
}
