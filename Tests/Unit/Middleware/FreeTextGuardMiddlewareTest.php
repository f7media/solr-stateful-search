<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Middleware;

use F7Media\SolrStatefulSearch\Event\FreeTextTermRejectedEvent;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Middleware\FreeTextGuardMiddleware;
use F7Media\SolrStatefulSearch\Search\FreeTextVocabulary;
use F7Media\SolrStatefulSearch\Search\SuggestProvider;
use F7Media\SolrStatefulSearch\Security\RequestBinding;
use F7Media\SolrStatefulSearch\Security\TokenService;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingEventDispatcher;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingLogger;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingRequestHandler;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\SecurityFixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class FreeTextGuardMiddlewareTest extends TestCase
{
    use RequestFactoryTrait;
    use SecurityFixturesTrait;

    private RecordingEventDispatcher $eventDispatcher;

    private TokenService $tokenService;

    private SuggestProvider&MockObject $suggestProvider;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->eventDispatcher = new RecordingEventDispatcher();
        $this->tokenService = $this->tokenService();
        $this->suggestProvider = $this->createMock(SuggestProvider::class);
        $this->logger = new RecordingLogger();
    }

    private function subject(): FreeTextGuardMiddleware
    {
        return new FreeTextGuardMiddleware($this->tokenService, new RequestBinding(), new FreeTextVocabulary($this->suggestProvider), $this->pluginRecordFinder(), $this->eventDispatcher, $this->logger);
    }

    /**
     * @return array<string, mixed>
     */
    private function suggestModeSetup(): array
    {
        return $this->searchSettingsSetup(['freeText.' => ['mode' => 'suggest']]);
    }

    #[Test]
    public function openModePassesThrough(): void
    {
        $this->suggestProvider->expects(self::never())->method('areIndexed');

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['q' => 'anything']],
            typoScriptSetup: $this->searchSettingsSetup(['freeText.' => ['mode' => 'open']]),
        );

        $this->subject()->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
    }

    /**
     * A misspelt mode gates like `suggest` and says so in the log, on each
     * request that carries a query, until the constant is fixed.
     */
    #[Test]
    public function anInvalidModeGatesAndLogsAWarning(): void
    {
        $this->suggestProvider->method('areIndexed')->willReturn(false);

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['q' => 'anything']],
            typoScriptSetup: $this->searchSettingsSetup(['freeText.' => ['mode' => 'sugest']]),
        );

        $response = $this->subject()->process($request, $handler);

        self::assertSame('dropped', $response->getHeaderLine(Protocol::HEADER_FREE_TEXT));
        self::assertCount(1, $this->logger->messages('warning'));
        self::assertSame('sugest', $this->logger->records[0]['context']['mode']);
    }

    #[Test]
    public function aDroppedTermTravelsAsARequestAttributeForTheTemplates(): void
    {
        $this->suggestProvider->method('areIndexed')->willReturn(false);
        $handler = new RecordingRequestHandler();

        $this->subject()->process($this->routedRequest(query: ['tx_solr' => ['q' => 'nonword']], typoScriptSetup: $this->suggestModeSetup()), $handler);

        self::assertSame('nonword', $handler->lastRequest()?->getAttribute(FreeTextGuardMiddleware::ATTRIBUTE_DROPPED_TERM));
    }

    #[Test]
    public function aValidModeLogsNothing(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            query: ['tx_solr' => ['q' => 'anything']],
            typoScriptSetup: $this->searchSettingsSetup(['freeText.' => ['mode' => 'open']]),
        );

        $this->subject()->process($request, $handler);

        self::assertSame([], $this->logger->records);
    }

    #[Test]
    public function noQPassesThrough(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(query: ['tx_solr' => ['filter' => ['a:1']]], typoScriptSetup: $this->suggestModeSetup());

        $this->subject()->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
    }

    #[Test]
    public function postWithValidSuggestionTokenReplacesQWithTheTokenTerm(): void
    {
        $this->suggestProvider->expects(self::never())->method('areIndexed');

        $token = $this->tokenService->issueSuggestion('vintage', 'main', 1, 0);
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'typed-differently'], Protocol::SUGGESTION_FIELD => $token],
            typoScriptSetup: $this->suggestModeSetup(),
        );

        $this->subject()->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame('vintage', $body['tx_solr']['q']);
    }

    #[Test]
    public function suggestionTokenForAnotherSiteIsIgnoredAndFallsBackToAdmissibility(): void
    {
        $token = $this->tokenService->issueSuggestion('vintage', 'other-site', 1, 0);
        $this->suggestProvider->method('areIndexed')->willReturn(true);

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'typed'], Protocol::SUGGESTION_FIELD => $token],
            typoScriptSetup: $this->suggestModeSetup(),
        );

        $this->subject()->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame('typed', $body['tx_solr']['q']);
    }

    #[Test]
    public function garbageInTheSuggestionFieldIsIgnored(): void
    {
        $this->suggestProvider->method('areIndexed')->willReturn(true);

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'typed'], Protocol::SUGGESTION_FIELD => 'not-a-token'],
            typoScriptSetup: $this->suggestModeSetup(),
        );

        $this->subject()->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame('typed', $body['tx_solr']['q']);
    }

    #[Test]
    public function admissibleQPassesUnchanged(): void
    {
        $this->suggestProvider->method('areIndexed')->willReturn(true);

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'realword']],
            typoScriptSetup: $this->suggestModeSetup(),
        );

        $this->subject()->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame('realword', $body['tx_solr']['q']);
        self::assertFalse($this->eventDispatcher->wasDispatched(FreeTextTermRejectedEvent::class));
    }

    #[Test]
    public function inadmissiblePostQIsDroppedFromTheBody(): void
    {
        $this->suggestProvider->method('areIndexed')->willReturn(false);

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'garbledxyz', 'filter' => ['a:1']]],
            typoScriptSetup: $this->suggestModeSetup(),
        );

        $response = $this->subject()->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertArrayNotHasKey('q', $body['tx_solr']);
        self::assertSame(['a:1'], $body['tx_solr']['filter']);
        self::assertSame('dropped', $response->getHeaderLine(Protocol::HEADER_FREE_TEXT));

        $events = $this->eventDispatcher->eventsOf(FreeTextTermRejectedEvent::class);
        self::assertCount(1, $events);
        /** @var FreeTextTermRejectedEvent $event */
        $event = $events[0];
        self::assertSame('garbledxyz', $event->term);
    }

    #[Test]
    public function getInadmissibleQIsDroppedFromTheQueryParams(): void
    {
        $this->suggestProvider->method('areIndexed')->willReturn(false);

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'GET',
            query: ['tx_solr' => ['q' => 'garbledxyz']],
            typoScriptSetup: $this->suggestModeSetup(),
        );

        $this->subject()->process($request, $handler);

        $lastRequest = $handler->lastRequest();
        self::assertNotNull($lastRequest);
        $query = $lastRequest->getQueryParams();
        self::assertArrayNotHasKey('tx_solr', $query);
    }

    #[Test]
    public function getAdmissibleQIsKept(): void
    {
        $this->suggestProvider->method('areIndexed')->willReturn(true);

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(
            method: 'GET',
            query: ['tx_solr' => ['q' => 'realword']],
            typoScriptSetup: $this->suggestModeSetup(),
        );

        $this->subject()->process($request, $handler);

        $lastRequest = $handler->lastRequest();
        self::assertNotNull($lastRequest);
        self::assertSame('realword', $lastRequest->getQueryParams()['tx_solr']['q']);
    }

    /**
     * The vocabulary check costs a Solr query per word and runs on GET without
     * a token, so terms beyond the caps are dropped before Solr is asked anything.
     *
     * @return array<string, array{0: string}>
     */
    public static function oversizedTerms(): array
    {
        return [
            'too many words' => [implode(' ', array_fill(0, FreeTextVocabulary::MAX_TERM_WORDS + 1, 'word'))],
            'too long' => [str_repeat('a', FreeTextVocabulary::MAX_TERM_LENGTH + 1)],
        ];
    }

    #[Test]
    #[DataProvider('oversizedTerms')]
    public function oversizedTermIsDroppedWithoutAskingSolr(string $term): void
    {
        $this->suggestProvider->expects(self::never())->method('areIndexed');

        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => $term]], typoScriptSetup: $this->suggestModeSetup());

        $response = $this->subject()->process($request, $handler);

        self::assertSame('dropped', $response->getHeaderLine(Protocol::HEADER_FREE_TEXT));
        self::assertArrayNotHasKey('tx_solr', $handler->lastRequest()?->getQueryParams() ?? []);
    }

    #[Test]
    public function termAtTheCapsIsStillChecked(): void
    {
        $this->suggestProvider->expects(self::once())->method('areIndexed')->willReturn(true);

        $term = implode(' ', array_fill(0, FreeTextVocabulary::MAX_TERM_WORDS, 'word'));
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => $term]], typoScriptSetup: $this->suggestModeSetup());

        $response = $this->subject()->process($request, new RecordingRequestHandler());

        self::assertSame('', $response->getHeaderLine(Protocol::HEADER_FREE_TEXT));
    }

    /**
     * @return array<string, mixed>
     */
    private function noindexSetup(bool $noindex = true): array
    {
        return $this->searchSettingsSetup(['freeText.' => ['mode' => 'open', 'noindex' => $noindex ? '1' : '0']]);
    }

    #[Test]
    public function getWithAQueryIsMarkedNoindex(): void
    {
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => 'paris']], typoScriptSetup: $this->noindexSetup());

        $response = $this->subject()->process($request, new RecordingRequestHandler());

        self::assertSame('noindex, follow', $response->getHeaderLine('X-Robots-Tag'));
    }

    #[Test]
    public function headWithAQueryIsMarkedNoindex(): void
    {
        $request = $this->routedRequest(method: 'HEAD', query: ['tx_solr' => ['q' => 'paris']], typoScriptSetup: $this->noindexSetup());

        self::assertSame('noindex, follow', $this->subject()->process($request, new RecordingRequestHandler())->getHeaderLine('X-Robots-Tag'));
    }

    #[Test]
    public function getWithoutAQueryIsNotMarked(): void
    {
        $request = $this->routedRequest(query: ['tx_solr' => ['filter' => ['language:fr']]], typoScriptSetup: $this->noindexSetup());

        self::assertFalse($this->subject()->process($request, new RecordingRequestHandler())->hasHeader('X-Robots-Tag'));
    }

    #[Test]
    public function getWithAnEmptyQueryIsNotMarked(): void
    {
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => '  ']], typoScriptSetup: $this->noindexSetup());

        self::assertFalse($this->subject()->process($request, new RecordingRequestHandler())->hasHeader('X-Robots-Tag'));
    }

    #[Test]
    public function postWithAQueryInTheBodyIsNotMarked(): void
    {
        $request = $this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => ['q' => 'paris']], typoScriptSetup: $this->noindexSetup());

        self::assertFalse($this->subject()->process($request, new RecordingRequestHandler())->hasHeader('X-Robots-Tag'));
    }

    #[Test]
    public function withTheSettingOffNothingIsMarked(): void
    {
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => 'paris']], typoScriptSetup: $this->noindexSetup(false));

        self::assertFalse($this->subject()->process($request, new RecordingRequestHandler())->hasHeader('X-Robots-Tag'));
    }

    #[Test]
    public function aPermalinkWithAQueryIsNotMarked(): void
    {
        $request = $this->routedRequest(query: ['tx_solr' => ['q' => 'paris'], 'latch_p' => 'paris-abc123'], typoScriptSetup: $this->noindexSetup());

        self::assertFalse($this->subject()->process($request, new RecordingRequestHandler())->hasHeader('X-Robots-Tag'));
    }
}
