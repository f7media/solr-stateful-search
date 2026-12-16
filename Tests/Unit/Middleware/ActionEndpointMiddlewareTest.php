<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Middleware;

use F7Media\SolrStatefulSearch\Endpoint\PermalinkHandler;
use F7Media\SolrStatefulSearch\Endpoint\SuggestHandler;
use F7Media\SolrStatefulSearch\Event\BeforeSearchRequestIsHandledEvent;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Middleware\ActionEndpointMiddleware;
use F7Media\SolrStatefulSearch\Security\FetchMetadataCheck;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingEventDispatcher;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingRequestHandler;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;

final class ActionEndpointMiddlewareTest extends TestCase
{
    use RequestFactoryTrait;

    private RecordingEventDispatcher $eventDispatcher;

    private SuggestHandler&MockObject $suggestHandler;

    private PermalinkHandler&MockObject $permalinkHandler;

    protected function setUp(): void
    {
        $this->eventDispatcher = new RecordingEventDispatcher();
        $this->suggestHandler = $this->createMock(SuggestHandler::class);
        $this->permalinkHandler = $this->createMock(PermalinkHandler::class);
    }

    private function subject(): ActionEndpointMiddleware
    {
        return new ActionEndpointMiddleware(
            $this->suggestHandler,
            $this->permalinkHandler,
            $this->eventDispatcher,
            new ResponseFactory(),
            new StreamFactory(),
            new FetchMetadataCheck(),
        );
    }

    #[Test]
    public function getPassesThrough(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'GET');

        $this->subject()->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
    }

    /**
     * A GET that costs a search — a tx_solr deep link, a permalink — is
     * subject to admission control like a POST, under its own action value, and gets no origin
     * check.
     */
    #[Test]
    public function getWithTxSolrFiresTheAdmissionEventAsSearchGetAndPassesThrough(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => 'x']], headers: ['Sec-Fetch-Site' => 'cross-site']);

        $this->subject()->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
        $events = $this->eventDispatcher->eventsOf(BeforeSearchRequestIsHandledEvent::class);
        self::assertCount(1, $events);
        /** @var BeforeSearchRequestIsHandledEvent $event */
        $event = $events[0];
        self::assertSame(Protocol::ACTION_SEARCH_GET, $event->action);
    }

    #[Test]
    public function getOfAPermalinkFiresTheAdmissionEventAsPermalinkGet(): void
    {
        $handler = new RecordingRequestHandler();
        $byQuery = $this->routedRequest(query: [Protocol::PERMALINK_PARAMETER => 'fr-k3x9qa']);
        $byRoute = $this->routedRequest()->withAttribute('routing', new PageArguments(1, '0', [Protocol::PERMALINK_PARAMETER => 'fr-k3x9qa']));

        $this->subject()->process($byQuery, $handler);
        $this->subject()->process($byRoute, $handler);

        $actions = array_map(static fn (object $event): ?string => $event instanceof BeforeSearchRequestIsHandledEvent ? $event->action : null, $this->eventDispatcher->eventsOf(BeforeSearchRequestIsHandledEvent::class));
        self::assertSame([Protocol::ACTION_PERMALINK_GET, Protocol::ACTION_PERMALINK_GET], $actions);
        self::assertSame(2, $handler->callCount());
    }

    #[Test]
    public function refusedGetReturnsTheListenerResponse(): void
    {
        $refusal = new Response()->withStatus(429);
        $this->eventDispatcher->listen(
            BeforeSearchRequestIsHandledEvent::class,
            static fn (BeforeSearchRequestIsHandledEvent $event) => $event->setResponse($refusal),
        );
        $handler = new RecordingRequestHandler();

        $response = $this->subject()->process($this->routedRequest(query: ['tx_solr' => ['q' => 'x']]), $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(429, $response->getStatusCode());
    }

    #[Test]
    public function plainGetDispatchesNoEvent(): void
    {
        $this->subject()->process($this->routedRequest(query: ['utm_source' => 'x']), new RecordingRequestHandler());

        self::assertFalse($this->eventDispatcher->wasDispatched(BeforeSearchRequestIsHandledEvent::class));
    }

    #[Test]
    public function postWithoutActionAndWithoutTxSolrPassesThroughWithoutDispatchingTheEvent(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: ['unrelated' => 'value']);

        $this->subject()->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        self::assertFalse($this->eventDispatcher->wasDispatched(BeforeSearchRequestIsHandledEvent::class));
    }

    #[Test]
    public function unknownActionReturns400Json(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', headers: [Protocol::ACTION_HEADER => 'bogus-action']);

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['error' => 'unknown-action'], json_decode((string)$response->getBody(), true));
    }

    /**
     * A page the page cache serves without a USER_INT has no computed
     * TypoScript setup, so it is no search page and no action can be answered for it.
     */
    #[Test]
    public function actionOnAPageWithoutTypoScriptSetupIs404BeforeOriginAndAdmission(): void
    {
        $handler = new RecordingRequestHandler();
        $this->suggestHandler->expects(self::never())->method('suggest');
        $request = $this->routedRequest(method: 'POST', headers: [Protocol::ACTION_HEADER => Protocol::ACTION_SUGGEST, 'Sec-Fetch-Site' => 'same-origin'])
            ->withAttribute('frontend.typoscript', new FrontendTypoScript(new RootNode(), [], [], []));

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'not-a-search-page'], json_decode((string)$response->getBody(), true));
        self::assertFalse($this->eventDispatcher->wasDispatched(BeforeSearchRequestIsHandledEvent::class));
    }

    #[Test]
    public function searchHtmlActionWithSameOriginFetchSiteIsRoutedToTheHandler(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', headers: [
            Protocol::ACTION_HEADER => Protocol::ACTION_SEARCH_HTML,
            'Sec-Fetch-Site' => 'same-origin',
        ]);

        $this->subject()->process($request, $handler);

        self::assertTrue($handler->wasCalled());
    }

    #[Test]
    public function suggestActionWithSameOriginFetchSiteIsRoutedToTheSuggestController(): void
    {
        $expected = new Response()->withStatus(200);
        $this->suggestHandler->expects(self::once())->method('suggest')->willReturn($expected);

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', headers: [
            Protocol::ACTION_HEADER => Protocol::ACTION_SUGGEST,
            'Sec-Fetch-Site' => 'same-origin',
        ]);

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame($expected, $response);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function crossOriginFetchSiteProvider(): array
    {
        return [
            'cross-site' => ['cross-site'],
            'same-site' => ['same-site'],
        ];
    }

    #[Test]
    #[DataProvider('crossOriginFetchSiteProvider')]
    public function actionWithNonSameOriginFetchSiteIsRefused(string $fetchSite): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', headers: [
            Protocol::ACTION_HEADER => Protocol::ACTION_SEARCH_HTML,
            'Sec-Fetch-Site' => $fetchSite,
        ]);

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error' => 'cross-origin'], json_decode((string)$response->getBody(), true));
    }

    #[Test]
    public function actionWithNoSecFetchSiteButMatchingOriginIsAllowed(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', headers: [
            Protocol::ACTION_HEADER => Protocol::ACTION_SEARCH_HTML,
            'Origin' => 'https://example.test',
        ]);

        $this->subject()->process($request, $handler);

        self::assertTrue($handler->wasCalled());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function mismatchingOriginProvider(): array
    {
        return [
            'scheme mismatch' => ['http://example.test'],
            'host mismatch' => ['https://evil.test'],
            'port mismatch' => ['https://example.test:8443'],
        ];
    }

    #[Test]
    #[DataProvider('mismatchingOriginProvider')]
    public function actionWithMismatchingOriginIsRefused(string $origin): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', headers: [
            Protocol::ACTION_HEADER => Protocol::ACTION_SEARCH_HTML,
            'Origin' => $origin,
        ]);

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function actionWithNeitherHeaderIsRefused(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', headers: [
            Protocol::ACTION_HEADER => Protocol::ACTION_SEARCH_HTML,
        ]);

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function plainFormPostWithNeitherHeaderIsAllowed(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => ['q' => 'x']]);

        $this->subject()->process($request, $handler);

        self::assertTrue($handler->wasCalled());
    }

    #[Test]
    public function plainFormPostWithForeignOriginIsRefused(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'x']],
            headers: ['Origin' => 'https://evil.test'],
        );

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function admissionListenerResponseIsReturnedForAnActionAndHandlerIsNotCalled(): void
    {
        $refusal = new Response()->withStatus(429);
        $this->eventDispatcher->listen(
            BeforeSearchRequestIsHandledEvent::class,
            static fn (BeforeSearchRequestIsHandledEvent $event) => $event->setResponse($refusal),
        );

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', headers: [
            Protocol::ACTION_HEADER => Protocol::ACTION_SEARCH_HTML,
            'Sec-Fetch-Site' => 'same-origin',
        ]);

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(429, $response->getStatusCode());
    }

    #[Test]
    public function admissionListenerResponseIsReturnedForAFormPostAndHandlerIsNotCalled(): void
    {
        $refusal = new Response()->withStatus(429);
        $this->eventDispatcher->listen(
            BeforeSearchRequestIsHandledEvent::class,
            static fn (BeforeSearchRequestIsHandledEvent $event) => $event->setResponse($refusal),
        );

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => ['q' => 'x']]);

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(429, $response->getStatusCode());
    }

    /**
     * A plugin-field-only form POST gets the same origin check and admission as any other.
     */
    #[Test]
    public function pluginFieldOnlyFormPostWithForeignOriginIsRefused(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: [Protocol::PLUGIN_FIELD => '12'],
            headers: ['Origin' => 'https://evil.example'],
        );

        $response = $this->subject()->process($request, $handler);

        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($handler->wasCalled());
    }
}
