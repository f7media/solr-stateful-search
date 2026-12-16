<?php

declare(strict_types=1);

namespace F7Media\LatchFixture\EventListener;

use F7Media\SolrStatefulSearch\Event\BeforeSearchRequestIsHandledEvent;
use F7Media\SolrStatefulSearch\Http\Protocol;
use Psr\Http\Message\ResponseFactoryInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\NormalizedParams;

/**
 * At most N search requests per client address per window. Counted in a cache of its
 * own (configure `latch_search_budget` with a short defaultLifetime), so the counter
 * expires with the window.
 *
 * The bench's own budget, switched by the environment variable `LATCH_BUDGET` or by the file
 * `var/latch-budget`. Not the shipped ClientBudgetListener: the bench runs on private addresses,
 * which that one never limits, and it switches the budget between cells without a cache flush.
 */
final class SearchBudgetListener
{
    public function __construct(
        private readonly CacheManager $cacheManager,
        private readonly ResponseFactoryInterface $responseFactory,
    ) {
    }

    #[AsEventListener]
    public function __invoke(BeforeSearchRequestIsHandledEvent $event): void
    {
        [$budget, $window] = $this->budgetAndWindow();
        if ($budget <= 0) {
            return;
        }

        if ($event->action === Protocol::ACTION_SUGGEST) {
            return;
        }

        $params = $event->request->getAttribute('normalizedParams');
        $client = $params instanceof NormalizedParams ? $params->getRemoteAddress() : '';
        if ($client === '') {
            return;
        }

        $cache = $this->cacheManager->getCache('latch_search_budget');
        $key = 'c' . sha1($client . '|' . intdiv(time(), $window));
        $count = (int)$cache->get($key) + 1;
        $cache->set($key, $count, [], $window);

        if ($count > $budget) {
            $event->setResponse(
                $this->responseFactory->createResponse(429)->withHeader('Retry-After', (string)$window),
            );
        }
    }

    /**
     * Read per request: the environment wins, then the file `var/latch-budget` ("<budget>" or
     * "<budget> <window>"). A budget of 0 switches the listener off.
     *
     * @return array{int, int} budget (requests) and window (seconds)
     */
    private function budgetAndWindow(): array
    {
        $budget = getenv('LATCH_BUDGET');
        $window = getenv('LATCH_BUDGET_WINDOW');
        if ($budget === false || $budget === '') {
            $file = Environment::getVarPath() . '/latch-budget';
            $parts = is_file($file) ? preg_split('/\s+/', trim((string)file_get_contents($file))) : false;
            $budget = $parts[0] ?? '';
            $window = $parts[1] ?? '';
        }

        $window = (int)$window > 0 ? (int)$window : 60;

        return [(int)$budget, $window];
    }
}
