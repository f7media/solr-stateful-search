<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Cache;

use F7Media\SolrStatefulSearch\Cache\ResultCacheKeyFactory;
use F7Media\SolrStatefulSearch\Event\ModifyResultCacheKeyEvent;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\State\SearchStateCanonicalizer;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\FakeFrontendUser;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingEventDispatcher;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class ResultCacheKeyFactoryTest extends TestCase
{
    use RequestFactoryTrait;

    private RecordingEventDispatcher $eventDispatcher;

    private ResultCacheKeyFactory $subject;

    protected function setUp(): void
    {
        $this->eventDispatcher = new RecordingEventDispatcher();
        $this->subject = new ResultCacheKeyFactory(new SearchStateCanonicalizer(), $this->eventDispatcher);
    }

    #[Test]
    public function keyVariesOnPage(): void
    {
        $a = $this->keyFor($this->requestFor(pageId: 1));
        $b = $this->keyFor($this->requestFor(pageId: 2));

        self::assertNotSame($a, $b);
    }

    #[Test]
    public function keyVariesOnSite(): void
    {
        $a = $this->keyFor($this->requestFor(siteIdentifier: 'main'));
        $b = $this->keyFor($this->requestFor(siteIdentifier: 'second'));

        self::assertNotSame($a, $b);
    }

    #[Test]
    public function keyVariesOnLanguage(): void
    {
        $a = $this->keyFor($this->requestFor(languageId: 0));
        $b = $this->keyFor($this->requestFor(languageId: 1));

        self::assertNotSame($a, $b);
    }

    #[Test]
    public function keyVariesOnPageType(): void
    {
        $a = $this->keyFor($this->requestFor(pageType: '0'));
        $b = $this->keyFor($this->requestFor(pageType: '7384'));

        self::assertNotSame($a, $b);
    }

    #[Test]
    public function keyVariesOnPlugin(): void
    {
        $a = $this->keyFor($this->requestFor(), 1);
        $b = $this->keyFor($this->requestFor(), 2);

        self::assertNotSame($a, $b);
    }

    #[Test]
    public function keyVariesOnSessionPerPagePerPage(): void
    {
        $withoutUser = $this->keyFor($this->requestFor());
        $withUser = $this->keyFor($this->requestFor()->withAttribute('frontend.user', new FakeFrontendUser(['tx_solr_resultsPerPage' => 50])));

        self::assertNotSame($withoutUser, $withUser);
    }

    #[Test]
    public function filterOrderDoesNotVaryTheKey(): void
    {
        $a = $this->keyFor($this->requestFor(bodyArguments: ['filter' => ['author:A', 'journal:B']]));
        $b = $this->keyFor($this->requestFor(bodyArguments: ['filter' => ['journal:B', 'author:A']]));

        self::assertSame($a, $b);
    }

    #[Test]
    public function duplicateFiltersDoNotVaryTheKey(): void
    {
        $a = $this->keyFor($this->requestFor(bodyArguments: ['filter' => ['author:A']]));
        $b = $this->keyFor($this->requestFor(bodyArguments: ['filter' => ['author:A', 'author:A']]));

        self::assertSame($a, $b);
    }

    #[Test]
    public function modifyResultCacheKeyEventPartVariesTheKey(): void
    {
        $this->eventDispatcher->listen(
            ModifyResultCacheKeyEvent::class,
            static fn (ModifyResultCacheKeyEvent $event) => $event->addPart('device', 'mobile'),
        );

        $withoutListener = new ResultCacheKeyFactory(new SearchStateCanonicalizer(), new RecordingEventDispatcher());
        $a = $withoutListener->forRequest($this->requestFor(), SearchArguments::fromRequest($this->requestFor()), 1, SearchArguments::fromRequest($this->requestFor())->bodyArguments ?? []);
        $b = $this->subject->forRequest($this->requestFor(), SearchArguments::fromRequest($this->requestFor()), 1, SearchArguments::fromRequest($this->requestFor())->bodyArguments ?? []);

        self::assertNotSame($a, $b);
    }

    private function keyFor(ServerRequestInterface $request, int $pluginId = 1): string
    {
        $arguments = SearchArguments::fromRequest($request);

        return $this->subject->forRequest($request, $arguments, $pluginId, $arguments->bodyArguments ?? []);
    }

    /**
     * @param array<array-key, mixed> $bodyArguments
     */
    private function requestFor(
        int $pageId = 1,
        string $siteIdentifier = 'main',
        int $languageId = 0,
        string $pageType = '0',
        array $bodyArguments = ['q' => 'vintage'],
    ): ServerRequestInterface {
        return $this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => $bodyArguments],
            siteIdentifier: $siteIdentifier,
            pageId: $pageId,
            pageType: $pageType,
            languageId: $languageId,
        );
    }
}
