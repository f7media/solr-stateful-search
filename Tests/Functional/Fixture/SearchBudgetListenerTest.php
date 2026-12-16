<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Fixture;

use F7Media\SolrStatefulSearch\Event\BeforeSearchRequestIsHandledEvent;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Tests\Functional\Support\SolrSite;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The fixture's SearchBudgetListener is the bench's own budget listener (`Build/bench`).
 * Events go through TYPO3's event dispatcher with the fixture loaded, so the test also proves the
 * listener registers as printed: the 1.0.0 manual imported Symfony's AsEventListener, which TYPO3
 * does not autoconfigure, and a listener copied from it was silently never called.
 */
final class SearchBudgetListenerTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'reports', 'scheduler', 'tstemplate'];

    protected array $testExtensionsToLoad = [
        'apache-solr-for-typo3/solr',
        'f7media/solr-stateful-search',
        'f7media/latch-fixture',
    ];

    protected array $configurationToUseInTestInstance = [
        'SYS' => ['encryptionKey' => SolrSite::ENCRYPTION_KEY],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        putenv('LATCH_BUDGET_WINDOW=3600');
        putenv('LATCH_BUDGET=60');
    }

    protected function tearDown(): void
    {
        putenv('LATCH_BUDGET');
        putenv('LATCH_BUDGET_WINDOW');
        $file = $this->budgetFile();
        if (is_file($file)) {
            unlink($file);
        }
        parent::tearDown();
    }

    #[Test]
    public function the61stSearchOfOneAddressGetsA429(): void
    {

        for ($i = 1; $i <= 60; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML), 'request ' . $i);
        }

        $response = $this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML);
        self::assertNotNull($response);
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('3600', $response->getHeaderLine('Retry-After'));
    }

    #[Test]
    public function anotherAddressIsUnaffected(): void
    {
        for ($i = 1; $i <= 61; ++$i) {
            $this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML);
        }
        self::assertNotNull($this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML));

        self::assertNull($this->dispatch('203.0.113.2', Protocol::ACTION_SEARCH_HTML));
    }

    #[Test]
    public function suggestIsNeverCounted(): void
    {
        for ($i = 1; $i <= 59; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML));
        }
        for ($i = 1; $i <= 20; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1', Protocol::ACTION_SUGGEST));
        }

        self::assertNull($this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML), '60th search');
        self::assertNotNull($this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML), '61st search');
    }

    #[Test]
    public function withoutABudgetNothingIsCounted(): void
    {
        putenv('LATCH_BUDGET');
        self::assertFileDoesNotExist($this->budgetFile());

        for ($i = 1; $i <= 200; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML), 'request ' . $i);
        }
    }

    #[Test]
    public function theFileSwitchesTheBudgetWhenTheEnvironmentIsUnset(): void
    {
        putenv('LATCH_BUDGET');
        GeneralUtility::mkdir_deep(dirname($this->budgetFile()));
        file_put_contents($this->budgetFile(), "3 3600\n");

        for ($i = 1; $i <= 3; ++$i) {
            self::assertNull($this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML), 'request ' . $i);
        }

        $response = $this->dispatch('203.0.113.1', Protocol::ACTION_SEARCH_HTML);
        self::assertNotNull($response);
        self::assertSame(429, $response->getStatusCode());
    }

    private function budgetFile(): string
    {
        return Environment::getVarPath() . '/latch-budget';
    }

    /**
     * @phpstan-impure the listener counts in the cache, so the same call answers differently over time
     */
    private function dispatch(string $address, string $action): ?ResponseInterface
    {
        $server = ['REMOTE_ADDR' => $address];
        $request = new ServerRequest('https://website.local/search', 'POST', 'php://input', [], $server)
            ->withAttribute('normalizedParams', NormalizedParams::createFromRequest(
                new ServerRequest('https://website.local/search', 'POST', 'php://input', [], $server),
                $GLOBALS['TYPO3_CONF_VARS']['SYS'],
            ));

        $event = new BeforeSearchRequestIsHandledEvent($request, $action);
        $this->get(EventDispatcherInterface::class)->dispatch($event);

        return $this->responseOf($event);
    }

    private function responseOf(BeforeSearchRequestIsHandledEvent $event): ?ResponseInterface
    {
        return $event->getResponse();
    }
}
