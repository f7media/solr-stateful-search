<?php

declare(strict_types=1);

namespace F7Media\LatchFixture\Command;

use F7Media\SolrStatefulSearch\Cache\CacheIdentifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Runs the garbage collection of the result cache (what the caching framework's scheduler task
 * does) and prints the row count of its table before and after, as one machine-readable line:
 * `rows_before=<n> rows_after=<m>`. Used by `Build/bench` to measure the Hardening chapter's
 * "collect garbage every 15 minutes" advice.
 */
#[AsCommand(
    name: 'latch:fixture:cache-gc',
    description: 'Collects garbage in the result cache and prints rows_before/rows_after.',
)]
class CacheGcCommand extends Command
{
    private const string TABLE = 'cache_' . CacheIdentifier::RESULTS;

    public function __construct(
        private readonly CacheManager $cacheManager,
        private readonly ConnectionPool $connectionPool,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $before = $this->countRows();
        $this->cacheManager->getCache(CacheIdentifier::RESULTS)->collectGarbage();
        $after = $this->countRows();

        $output->writeln(sprintf('rows_before=%d rows_after=%d', $before, $after));

        return Command::SUCCESS;
    }

    private function countRows(): int
    {
        return (int)$this->connectionPool->getConnectionForTable(self::TABLE)
            ->count('*', self::TABLE, []);
    }
}
