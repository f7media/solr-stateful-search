<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Command;

use F7Media\SolrStatefulSearch\Permalink\PermalinkRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes permalinks nobody has opened for a while.
 *
 * Every distinct shared state is a row, and a shared link that nobody follows any more is dead
 * weight. Run it from the scheduler (a "Execute console commands" task), for instance daily. A
 * deleted permalink redirects to the plain search page, so an old link degrades to a search, not
 * to an error.
 *
 * @internal
 */
#[AsCommand(
    name: 'solr-stateful-search:permalink:gc',
    description: 'Deletes permalinks that were not opened within the given number of days.',
)]
final class PermalinkGarbageCollectCommand extends Command
{
    private const int SECONDS_PER_DAY = 86400;

    public function __construct(
        private readonly PermalinkRepository $repository,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Delete permalinks not opened within this many days', '180');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = (int)$input->getOption('days');

        if ($days < 1) {
            $io->error('--days must be at least 1.');

            return Command::INVALID;
        }

        $deleted = $this->repository->deleteNotAccessedSince($this->clock->now()->getTimestamp() - $days * self::SECONDS_PER_DAY);
        $io->success(sprintf('Deleted %d permalink(s) not opened within %d days.', $deleted, $days));

        return Command::SUCCESS;
    }
}
