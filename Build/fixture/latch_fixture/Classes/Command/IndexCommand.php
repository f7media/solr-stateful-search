<?php

declare(strict_types=1);

namespace F7Media\LatchFixture\Command;

use ApacheSolrForTypo3\Solr\Domain\Index\IndexService;
use ApacheSolrForTypo3\Solr\Domain\Index\Queue\QueueInitializationService;
use ApacheSolrForTypo3\Solr\Domain\Site\SiteRepository;
use ApacheSolrForTypo3\Solr\IndexQueue\Queue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Initializes and runs EXT:solr's index queue for the "books" indexing
 * configuration, on every site that has it enabled.
 *
 * EXT:solr 14 ships no CLI command for this (unlike EXT:solr 12/13's
 * `solr:*` commands) - the only way to initialize/run the queue is the
 * backend module (interactive) or a Scheduler task (needs a task record and
 * `scheduler:run`, and only processes one site per task). This command
 * drives the same public service classes the Scheduler tasks use
 * (QueueInitializationService, IndexService) directly, so `Build/setup.sh`
 * has a single non-interactive entry point across all fixture sites. See
 * the extraction plan's Backport-13.md notes for the CLI-command removal.
 */
#[AsCommand(
    name: 'latch:fixture:index',
    description: 'Initializes and runs the Solr "books" index queue on every fixture site.',
)]
class IndexCommand extends Command
{
    public function __construct(
        private readonly SiteRepository $siteRepository,
        private readonly QueueInitializationService $queueInitializationService,
        private readonly Queue $queue,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Items processed per IndexService::indexItems() call.', '200')
            ->addOption('max-batches', null, InputOption::VALUE_REQUIRED, 'Safety cap on batches per site, in case indexing keeps failing.', '200');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $batchSize = (int)$input->getOption('batch-size');
        $maxBatches = (int)$input->getOption('max-batches');

        $sites = $this->siteRepository->getAvailableSites();
        if ($sites === []) {
            $io->warning('No sites with an enabled Solr connection found.');
            return Command::SUCCESS;
        }

        foreach ($sites as $site) {
            $configurationNames = $site->getSolrConfiguration()->getEnabledIndexQueueConfigurationNames();
            if (!in_array('books', $configurationNames, true)) {
                $io->writeln(sprintf('Site root %d: "books" index queue configuration not enabled, skipping.', $site->getRootPageId()));
                continue;
            }

            $io->section(sprintf('Site root %d (%s)', $site->getRootPageId(), $site->getDomain()));

            $this->queueInitializationService->initializeBySiteAndIndexConfiguration($site, 'books');
            $stats = $this->queue->getStatisticsBySite($site, 'books');
            $io->writeln(sprintf('Queue initialized: %d item(s) pending.', $stats->getPendingCount()));

            $indexService = GeneralUtility::makeInstance(IndexService::class, $site);
            $batches = 0;
            while ($stats->getPendingCount() > 0 && $batches < $maxBatches) {
                $indexService->indexItems($batchSize);
                $stats = $this->queue->getStatisticsBySite($site, 'books');
                ++$batches;
            }

            if ($stats->getPendingCount() > 0) {
                $io->warning(sprintf(
                    'Stopped after %d batches with %d item(s) still pending (%d failed). Check the "solr" log for details.',
                    $batches,
                    $stats->getPendingCount(),
                    $stats->getFailedCount(),
                ));
            } else {
                $io->writeln(sprintf('Indexed %d item(s) in %d batch(es), %d failed.', $stats->getSuccessCount(), $batches, $stats->getFailedCount()));
            }
        }

        $io->success('Index queue processing done.');

        return Command::SUCCESS;
    }
}
