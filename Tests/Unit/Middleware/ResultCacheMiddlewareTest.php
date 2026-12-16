<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Middleware;

use F7Media\SolrStatefulSearch\Cache\CacheIdentifier;
use F7Media\SolrStatefulSearch\Cache\ResultCacheKeyFactory;
use F7Media\SolrStatefulSearch\Cache\ResultCachePolicy;
use F7Media\SolrStatefulSearch\Event\ShouldCacheSearchResultEvent;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Middleware\ResultCacheMiddleware;
use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\FakeFrontendUser;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingEventDispatcher;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingRequestHandler;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\SecurityFixturesTrait;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\StubPluginRecordFinder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Security\ContentSecurityPolicy\ConsumableNonce;
use TYPO3\CMS\Frontend\Aspect\PreviewAspect;
use TYPO3\CMS\Frontend\Cache\CacheInstruction;

final class ResultCacheMiddlewareTest extends TestCase
{
    use RequestFactoryTrait;
    use SecurityFixturesTrait;

    private RecordingEventDispatcher $eventDispatcher;

    private Context $context;

    private CacheManager $cacheManager;

    protected function setUp(): void
    {
        $this->eventDispatcher = new RecordingEventDispatcher();
        $this->context = new Context();
        $this->context->setAspect('frontend.user', new UserAspect());
        $this->context->setAspect('backend.user', new UserAspect());
        $this->context->setAspect('workspace', new WorkspaceAspect(0));

        $this->cacheManager = new CacheManager();
        $this->cacheManager->registerCache(new VariableFrontend(CacheIdentifier::RESULTS, new TransientMemoryBackend()));
    }

    private function build(?int $resultCacheLifetime = 300, ?CacheManager $cacheManager = null, ?StubPluginRecordFinder $finder = null): ResultCacheMiddleware
    {
        return new ResultCacheMiddleware(
            $cacheManager ?? $this->cacheManager,
            $finder ?? new StubPluginRecordFinder(),
            new ResultCacheKeyFactory(new SearchStateCanonicalizer(), $this->eventDispatcher),
            new ResultCachePolicy($this->context, $this->eventDispatcher),
            new SearchStateCanonicalizer(),
            $this->extensionSettings($resultCacheLifetime),
            new ResponseFactory(),
            new StreamFactory(),
        );
    }

    private function requestWithPlugin(string $pluginId = '12', int $pageId = 1): ServerRequestInterface
    {
        return $this->routedRequest(
            method: 'POST',
            pageId: $pageId,
            parsedBody: ['tx_solr' => ['q' => 'vintage'], Protocol::PLUGIN_FIELD => $pluginId],
        );
    }

    private function htmlResponse(string $body = '<html>result</html>'): Response
    {
        return new Response()
            ->withStatus(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withBody(new StreamFactory()->createStream($body));
    }

    #[Test]
    public function missThenStoredThenHit(): void
    {
        $subject = $this->build();

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $response = $subject->process($this->requestWithPlugin(), $handler);

        self::assertSame(1, $handler->callCount());
        self::assertSame('miss', $response->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('<html>result</html>', (string)$response->getBody());

        // Same canonical request again: served from cache, handler not called a second time.
        $secondHandler = new RecordingRequestHandler($this->htmlResponse('<html>should-not-be-seen</html>'));
        $hit = $subject->process($this->requestWithPlugin(), $secondHandler);

        self::assertFalse($secondHandler->wasCalled());
        self::assertSame('hit', $hit->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('<html>result</html>', (string)$hit->getBody());
        self::assertSame('private, no-store', $hit->getHeaderLine('Cache-Control'));
        self::assertSame('text/html; charset=utf-8', $hit->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function hitReplaysStoredContentLanguage(): void
    {
        $subject = $this->build();

        $response = $this->htmlResponse()->withHeader('Content-Language', 'de');
        $subject->process($this->requestWithPlugin(), new RecordingRequestHandler($response));

        $hit = $subject->process($this->requestWithPlugin(), new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('de', $hit->getHeaderLine('Content-Language'));
    }

    #[Test]
    public function nonPostRequestsAreNeverCached(): void
    {
        $subject = $this->build();
        $handler = new RecordingRequestHandler($this->htmlResponse());

        $request = $this->routedRequest(method: 'GET', query: ['tx_solr' => ['q' => 'vintage']]);
        $response = $subject->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $response->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function responseIsNotStoredAndBypassIsMarked(): void
    {
        $subject = $this->build();

        $response = new Response()->withStatus(404)->withHeader('Content-Type', 'text/html');
        $result = $subject->process($this->requestWithPlugin(), new RecordingRequestHandler($response));

        self::assertSame('bypass', $result->getHeaderLine(Protocol::HEADER_CACHE));

        // A second identical request still misses the (empty) cache and calls the handler again.
        $secondHandler = new RecordingRequestHandler($this->htmlResponse());
        $subject->process($this->requestWithPlugin(), $secondHandler);
        self::assertTrue($secondHandler->wasCalled());
    }

    #[Test]
    public function nonHtmlResponseIsNotStored(): void
    {
        $subject = $this->build();

        $response = new Response()->withStatus(200)->withHeader('Content-Type', 'application/json');
        $result = $subject->process($this->requestWithPlugin(), new RecordingRequestHandler($response));

        self::assertSame('bypass', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function setCookieResponseIsNotStored(): void
    {
        $subject = $this->build();

        $response = $this->htmlResponse()->withHeader('Set-Cookie', 'a=b');
        $result = $subject->process($this->requestWithPlugin(), new RecordingRequestHandler($response));

        self::assertSame('bypass', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function consumedNonceIsNotStored(): void
    {
        $subject = $this->build();

        $nonce = new ConsumableNonce();
        $nonce->consumeInline();

        $request = $this->requestWithPlugin()->withAttribute('nonce', $nonce);
        $result = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('bypass', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function unconsumedNonceIsStillStorable(): void
    {
        $subject = $this->build();

        $nonce = new ConsumableNonce();
        $request = $this->requestWithPlugin()->withAttribute('nonce', $nonce);
        $result = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('miss', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function cacheInstructionDisabledDuringRenderIsNotStored(): void
    {
        $subject = $this->build();

        $instruction = new CacheInstruction();
        $request = $this->requestWithPlugin()->withAttribute('frontend.cache.instruction', $instruction);

        $handler = new class ($this->htmlResponse(), $instruction) extends RecordingRequestHandler {
            public function __construct(
                ResponseInterface $response,
                private readonly CacheInstruction $instruction,
            ) {
                parent::__construct($response);
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                // Content disables caching while it renders, e.g. a plugin with dynamic output.
                $this->instruction->disableCache('unit-test');

                return parent::handle($request);
            }
        };

        $result = $subject->process($request, $handler);

        self::assertSame('bypass', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function cacheInstructionDisabledBeforeRenderSkipsCachingEntirely(): void
    {
        $subject = $this->build();

        $instruction = new CacheInstruction();
        $instruction->disableCache('unit-test');
        $request = $this->requestWithPlugin()->withAttribute('frontend.cache.instruction', $instruction);

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $result = $subject->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function loggedInFrontendUserIsNotCached(): void
    {
        $subject = $this->build();

        $this->context->setAspect('frontend.user', $this->loggedInUserAspect());

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $result = $subject->process($this->requestWithPlugin(), $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function loggedInBackendUserIsNotCached(): void
    {
        $subject = $this->build();

        $this->context->setAspect('backend.user', $this->loggedInUserAspect());

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $result = $subject->process($this->requestWithPlugin(), $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function previewIsNotCached(): void
    {
        $subject = $this->build();

        $this->context->setAspect('frontend.preview', new PreviewAspect(true));

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $result = $subject->process($this->requestWithPlugin(), $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function nonLiveWorkspaceIsNotCached(): void
    {
        $subject = $this->build();

        $this->context->setAspect('workspace', new WorkspaceAspect(3));

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $result = $subject->process($this->requestWithPlugin(), $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function shouldCacheSearchResultEventSkipsCaching(): void
    {
        $this->eventDispatcher->listen(
            ShouldCacheSearchResultEvent::class,
            static fn (ShouldCacheSearchResultEvent $event) => $event->disableCaching(),
        );

        $subject = $this->build();

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $result = $subject->process($this->requestWithPlugin(), $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function txSolrInBothQueryAndBodyIsNeverCached(): void
    {
        $subject = $this->build();

        $request = $this->routedRequest(
            method: 'POST',
            pageId: 1,
            query: ['tx_solr' => ['q' => 'sneaky']],
            parsedBody: ['tx_solr' => ['q' => 'vintage'], Protocol::PLUGIN_FIELD => '12'],
        );

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $result = $subject->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $result->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function lifetimePassedToTheCacheIsTheConfiguredResultCacheLifetime(): void
    {
        // TransientMemoryBackend (used elsewhere in this file) ignores the lifetime it is passed,
        // so this test needs a backend that records it.
        $backend = new class extends TransientMemoryBackend {
            public ?int $lastLifetime = null;

            /**
             * @param list<string> $tags
             */
            public function set(string $entryIdentifier, mixed $data, array $tags = [], $lifetime = null): void
            {
                $this->lastLifetime = $lifetime;
                parent::set($entryIdentifier, $data, $tags, $lifetime);
            }
        };
        $cacheManager = new CacheManager();
        $cacheManager->registerCache(new VariableFrontend(CacheIdentifier::RESULTS, $backend));

        $subject = $this->build(resultCacheLifetime: 200, cacheManager: $cacheManager);

        $handler = new RecordingRequestHandler($this->htmlResponse());
        $subject->process($this->requestWithPlugin(), $handler);

        self::assertSame(200, $backend->lastLifetime);
    }

    #[Test]
    public function theMissResponseBodyIsStillReadableAfterwards(): void
    {
        $subject = $this->build();

        $handler = new RecordingRequestHandler($this->htmlResponse('<html>readable</html>'));
        $result = $subject->process($this->requestWithPlugin(), $handler);

        self::assertSame('<html>readable</html>', (string)$result->getBody());
    }

    private function loggedInUserAspect(): UserAspect
    {
        return new UserAspect(new FakeFrontendUser(record: ['uid' => 5]));
    }

    /**
     * Session data other than the keyed results-per-page (EXT:solr's last
     * searches, a cart) is per visitor and may be rendered, so it must keep the render out of
     * the shared cache.
     */
    #[Test]
    public function notCachedWhenTheSessionHoldsUnkeyedData(): void
    {
        $subject = $this->build();
        $request = $this->requestWithPlugin()
            ->withAttribute('frontend.user', new FakeFrontendUser(['tx_solr_lastSearches' => ['vintage']]));

        $response = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));
        $again = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('', $response->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('', $again->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function cachedWhenTheSessionHoldsOnlyTheKeyedPerPage(): void
    {
        $subject = $this->build();
        $request = $this->requestWithPlugin()
            ->withAttribute('frontend.user', new FakeFrontendUser(['tx_solr_resultsPerPage' => 25]));

        $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));
        $hit = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('hit', $hit->getHeaderLine(Protocol::HEADER_CACHE));
    }

    /**
     * A form that posts no tx_solr at all ("remove all filters") is still a
     * state POST — the empty state is the most common one and must be cacheable.
     */
    #[Test]
    public function pluginFieldOnlyPostIsCached(): void
    {
        $subject = $this->build();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: [Protocol::PLUGIN_FIELD => '12'],
        );

        $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));
        $hit = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('hit', $hit->getHeaderLine(Protocol::HEADER_CACHE));
    }

    /**
     * Plan §3.2 H8: the canonical key covers only what a search form posts, so a state carrying
     * anything else must not be stored — it could render differently under the same key.
     */
    #[Test]
    public function stateWithForeignArgumentsBypassesTheCache(): void
    {
        $subject = $this->build();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'vintage', 'grouping' => ['on']], Protocol::PLUGIN_FIELD => '12'],
        );

        $first = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));
        $second = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('bypass', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('bypass', $second->getHeaderLine(Protocol::HEADER_CACHE));
    }

    /**
     * A body field outside the protocol is another plugin's input on the same
     * page. The render depends on it, the key did not, so the first visitor to post it chose what
     * every visitor of the plain state saw. Never stored, never served.
     */
    #[Test]
    public function bodyFieldsOutsideTheProtocolBypassTheCache(): void
    {
        $subject = $this->build();
        // Stand-in for the page render: a plugin that reflects what it was posted.
        $reflecting = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $body = (array)$request->getParsedBody();

                return new Response()->withStatus(200)
                    ->withHeader('Content-Type', 'text/html; charset=utf-8')
                    ->withBody(new StreamFactory()->createStream('<html>' . ($body['tx_other']['message'] ?? 'plain-render') . '</html>'));
            }
        };

        $attacker = $this->routedRequest(method: 'POST', parsedBody: [
            'tx_solr' => ['filter' => ['type:book']],
            Protocol::PLUGIN_FIELD => '12',
            'tx_other' => ['message' => 'ATTACKER-CONTROLLED'],
        ]);
        $victim = $this->routedRequest(method: 'POST', parsedBody: [
            'tx_solr' => ['filter' => ['type:book']],
            Protocol::PLUGIN_FIELD => '12',
        ]);

        $first = $subject->process($attacker, $reflecting);
        $second = $subject->process($victim, $reflecting);

        self::assertSame('bypass', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('miss', $second->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('<html>plain-render</html>', (string)$second->getBody());
    }

    /**
     * A value shape the vendor controller throws on is no render worth
     * keeping, and must not share a key with a well-formed state either.
     *
     * This exercises the middleware alone. In the shipped stack
     * {@see \F7Media\SolrStatefulSearch\Middleware\ArgumentShapeGuardMiddleware} drops
     * the malformed value before the cache sees the body, so the same POST answers `miss` or
     * `hit` there, cached as the well-formed state that remains, not `bypass`.
     */
    #[Test]
    public function malformedStateBypassesTheCache(): void
    {
        $subject = $this->build();
        $request = $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => ['vintage']], Protocol::PLUGIN_FIELD => '12'],
        );

        $response = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('bypass', $response->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function postWithAVerifiedPluginIdIsCached(): void
    {
        $subject = $this->build();
        $request = $this->requestWithPlugin('12');

        $first = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));
        $second = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('miss', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('hit', $second->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function postWithAPluginIdThatDoesNotVerifyPassesThroughUncached(): void
    {
        $subject = $this->build();

        $first = $subject->process($this->requestWithPlugin('99'), new RecordingRequestHandler($this->htmlResponse()));
        $handler = new RecordingRequestHandler($this->htmlResponse());
        $second = $subject->process($this->requestWithPlugin('99'), $handler);

        self::assertSame('', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('', $second->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertTrue($handler->wasCalled());
    }

    #[Test]
    public function postWithoutAPluginFieldPassesThroughUncached(): void
    {
        $subject = $this->build();
        $request = $this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => ['q' => 'vintage']]);

        $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));
        $handler = new RecordingRequestHandler($this->htmlResponse());
        $response = $subject->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        self::assertSame('', $response->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function invalidPluginFieldPassesThroughUncached(): void
    {
        $subject = $this->build();

        $response = $subject->process($this->requestWithPlugin('abc'), new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('', $response->getHeaderLine(Protocol::HEADER_CACHE));
    }

    #[Test]
    public function theCacheIsOffByDefault(): void
    {
        $finder = new StubPluginRecordFinder();
        $subject = $this->build(resultCacheLifetime: null, finder: $finder);
        $request = $this->requestWithPlugin('12');

        $first = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));
        $second = $subject->process($request, new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame('', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('', $second->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame(0, $finder->callCount());
    }

    #[Test]
    public function withTheCacheTurnedOffTheFinderIsNeverAsked(): void
    {
        $finder = new StubPluginRecordFinder();
        $subject = $this->build(resultCacheLifetime: 0, finder: $finder);

        $response = $subject->process($this->requestWithPlugin('12'), new RecordingRequestHandler($this->htmlResponse()));

        self::assertSame(0, $finder->callCount());
        self::assertSame('', $response->getHeaderLine(Protocol::HEADER_CACHE));
    }

    /**
     * The plugin id is part of the key: two plugins on a page scope their searches differently.
     */
    #[Test]
    public function postsDifferingOnlyInThePluginFieldDoNotShareAnEntry(): void
    {
        $subject = $this->build();

        $first = $subject->process($this->requestWithPlugin('12'), new RecordingRequestHandler($this->htmlResponse('<html>plugin-12</html>')));
        $other = $subject->process($this->requestWithPlugin('13'), new RecordingRequestHandler($this->htmlResponse('<html>plugin-13</html>')));
        $again = $subject->process($this->requestWithPlugin('12'), new RecordingRequestHandler($this->htmlResponse('<html>unused</html>')));

        self::assertSame('miss', $first->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('miss', $other->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('<html>plugin-13</html>', (string)$other->getBody());
        self::assertSame('hit', $again->getHeaderLine(Protocol::HEADER_CACHE));
        self::assertSame('<html>plugin-12</html>', (string)$again->getBody());
    }
}
