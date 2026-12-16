<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Middleware;

use F7Media\SolrStatefulSearch\Event\ModifyAllowedQueryArgumentsEvent;
use F7Media\SolrStatefulSearch\Event\SearchArgumentsStrippedEvent;
use F7Media\SolrStatefulSearch\Event\StripReason;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Middleware\LegacyArgumentGuardMiddleware;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingEventDispatcher;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingRequestHandler;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\ResponseFactory;

final class LegacyArgumentGuardMiddlewareTest extends TestCase
{
    use RequestFactoryTrait;

    private RecordingEventDispatcher $eventDispatcher;

    protected function setUp(): void
    {
        $this->eventDispatcher = new RecordingEventDispatcher();
    }

    private function subject(): LegacyArgumentGuardMiddleware
    {
        return new LegacyArgumentGuardMiddleware(new ResponseFactory(), $this->eventDispatcher);
    }

    /**
     * @return array<string, mixed>
     */
    private function guardOnSetup(): array
    {
        return $this->searchSettingsSetup(['legacyArguments.' => ['guard' => '1']]);
    }

    #[Test]
    public function noTxSolrPassesThroughWithoutTouchingTypoScript(): void
    {
        $handler = new RecordingRequestHandler();
        // No frontend.typoscript attribute at all: if the guard read TypoScript here, this would fatal.
        $request = $this->routedRequest(query: ['other' => 'value']);

        $this->subject()->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
    }

    #[Test]
    public function guardOffPassesThrough(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(query: ['tx_solr' => ['filter' => ['a:1']]], typoScriptSetup: $this->searchSettingsSetup());

        $this->subject()->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function strippedKeysProvider(): array
    {
        return [
            'filter' => ['filter', ['a:1']],
            'page' => ['page', '2'],
            'sort' => ['sort', 'title asc'],
            'resultsPerPage' => ['resultsPerPage', '50'],
            'grouping' => ['grouping', '1'],
            'unknown' => ['somethingElse', 'value'],
        ];
    }

    #[Test]
    #[DataProvider('strippedKeysProvider')]
    public function getStripsEachDisallowedKey(string $key, mixed $value): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => [$key => $value]],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('stripped', $response->getHeaderLine(Protocol::HEADER_LEGACY_ARGUMENTS));
        self::assertStringNotContainsString('tx_solr', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function qIsPreservedOnGet(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['q' => 'vintage']],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $this->subject()->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame($request, $handler->lastRequest());
    }

    #[Test]
    public function qAsArrayIsStripped(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['q' => ['nested' => 'value']]],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(302, $response->getStatusCode());
    }

    #[Test]
    public function nestedArraysAreRebuiltCorrectlyInTheRedirectLocation(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['q' => 'vintage', 'filter' => ['author:Smith', 'journal:Nature']]],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $response = $this->subject()->process($request, $handler);

        $location = $response->getHeaderLine('Location');
        self::assertStringContainsString('tx_solr%5Bq%5D=vintage', $location);
        self::assertStringNotContainsString('filter', $location);
    }

    #[Test]
    public function otherQueryParametersArePreserved(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['filter' => ['a:1']], 'other' => 'kept'],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $response = $this->subject()->process($request, $handler);

        self::assertStringContainsString('other=kept', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function redirectStatusIsConfigurable(): void
    {
        $handler = new RecordingRequestHandler();
        $setup = $this->searchSettingsSetup(['legacyArguments.' => ['guard' => '1', 'redirectStatus' => 301]]);
        $request = $this->routedRequest(query: ['tx_solr' => ['filter' => ['a:1']]], typoScriptSetup: $setup);

        $response = $this->subject()->process($request, $handler);

        self::assertSame(301, $response->getStatusCode());
    }

    #[Test]
    public function modifyAllowedLegacyArgumentsEventCanAllowAnExtraKey(): void
    {
        $this->eventDispatcher->listen(
            ModifyAllowedQueryArgumentsEvent::class,
            static fn (ModifyAllowedQueryArgumentsEvent $event) => $event->allow('sort'),
        );

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['sort' => 'title asc']],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $this->subject()->process($request, $handler);

        self::assertTrue($handler->wasCalled());
    }

    #[Test]
    public function legacyArgumentsStrippedEventIsDispatchedWithTheStrippedKeys(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['filter' => ['a:1'], 'page' => '2']],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $this->subject()->process($request, $handler);

        $events = $this->eventDispatcher->eventsOf(SearchArgumentsStrippedEvent::class);
        self::assertCount(1, $events);
        /** @var SearchArgumentsStrippedEvent $event */
        $event = $events[0];
        self::assertSame(['filter', 'page'], $event->strippedArguments);
        self::assertSame(StripReason::Legacy, $event->reason);
    }

    #[Test]
    public function postWithoutAnyTokenPassesAndBodyIsReducedToPostArguments(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'x', 'filter' => ['a:1'], 'unknownKey' => 'gone']],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $this->subject()->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame(['q' => 'x', 'filter' => ['a:1']], $body['tx_solr']);

        $events = $this->eventDispatcher->eventsOf(SearchArgumentsStrippedEvent::class);
        self::assertCount(1, $events);
        /** @var SearchArgumentsStrippedEvent $event */
        $event = $events[0];
        self::assertSame(['unknownKey'], $event->strippedArguments);
        self::assertSame(StripReason::Legacy, $event->reason);
    }

    #[Test]
    public function postWithOnlyThePluginFieldPassesUntouched(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: [Protocol::PLUGIN_FIELD => '12'],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $response = $this->subject()->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame($request, $handler->lastRequest());
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function postWithTxSolrInBothQueryAndBodyIsRefused(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            query: ['tx_solr' => ['q' => 'sneaky']],
            parsedBody: ['tx_solr' => ['q' => 'x']],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('refused', $response->getHeaderLine(Protocol::HEADER_LEGACY_ARGUMENTS));
    }

    #[Test]
    public function postWithPluginFieldAndTxSolrInTheQueryIsRefused(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            query: ['tx_solr' => ['filter' => ['language:fr']]],
            parsedBody: [Protocol::PLUGIN_FIELD => '12'],
            typoScriptSetup: $this->guardOnSetup(),
        );

        $response = $this->subject()->process($request, $handler);

        self::assertFalse($handler->wasCalled());
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('refused', $response->getHeaderLine(Protocol::HEADER_LEGACY_ARGUMENTS));
    }
}
