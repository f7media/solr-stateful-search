<?php

declare(strict_types=1);

namespace F7Media\LatchFixture\Command;

use F7Media\LatchFixture\Csv\CatalogueRowMapper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Imports the Project Gutenberg catalogue CSV into tx_latchfixture_book.
 *
 * The catalogue (https://www.gutenberg.org/cache/epub/feeds/pg_catalog.csv)
 * is ~21 MB / ~75k rows, so it is stream-parsed with fgetcsv() and inserted
 * in batches rather than loaded into memory as a whole.
 */
#[AsCommand(
    name: 'latch:fixture:import',
    description: 'Imports the Project Gutenberg catalogue CSV into tx_latchfixture_book.',
)]
class ImportBookCommand extends Command
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CatalogueRowMapper $rowMapper,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of rows to import (0 = all).', '0')
            ->addOption('pid', null, InputOption::VALUE_REQUIRED, 'Storage page (pid) the imported records are created on.')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Path to a cached catalogue CSV. Downloaded to Build/fixture/data/pg_catalog.csv and reused if omitted.')
            ->addOption('truncate', null, InputOption::VALUE_NONE, 'Delete existing rows for --pid before importing (scoped to that pid, not the whole table).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('pid') === null) {
            $io->error('--pid is required (the storage page the imported book records are created on).');
            return Command::FAILURE;
        }
        $pid = (int)$input->getOption('pid');
        $limit = (int)$input->getOption('limit');
        $truncate = (bool)$input->getOption('truncate');

        // Default cache location: Build/fixture/data/pg_catalog.csv.
        $file = $input->getOption('file') ?: Environment::getProjectPath() . '/Build/fixture/data/pg_catalog.csv';

        if (!is_file($file)) {
            $io->writeln(sprintf('Cached catalogue not found at "%s", downloading...', $file));
            if (!$this->download($file, $io)) {
                $io->error('Download of the Gutenberg catalogue CSV failed.');
                return Command::FAILURE;
            }
        } else {
            $io->writeln(sprintf('Reusing cached catalogue at "%s".', $file));
        }

        $connection = $this->connectionPool->getConnectionForTable('tx_latchfixture_book');

        if ($truncate) {
            // Scoped to --pid rather than TRUNCATE TABLE: both fixture sites'
            // books share this one table (different storage pages), so a
            // plain truncate would also wipe out the other site's import.
            $deleted = $connection->delete('tx_latchfixture_book', ['pid' => $pid]);
            $io->writeln(sprintf('Deleted %d existing row(s) for pid %d.', $deleted, $pid));
        }

        $handle = fopen($file, 'rb');
        if ($handle === false) {
            $io->error(sprintf('Could not open "%s" for reading.', $file));
            return Command::FAILURE;
        }

        // PHP 8.4 deprecates the implicit default for $escape; the Gutenberg
        // catalogue does not use backslash-escaping inside quoted fields, so
        // disabling it (empty string) matches PHP's own recommended default.
        $header = fgetcsv($handle, escape: '');
        if ($header === false) {
            $io->error('Catalogue CSV is empty or unreadable.');
            fclose($handle);
            return Command::FAILURE;
        }

        $now = time();
        $imported = 0;
        $skipped = 0;
        $batch = [];

        $io->progressStart($limit > 0 ? $limit : 0);

        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if ($limit > 0 && $imported >= $limit) {
                break;
            }

            $mapped = $this->rowMapper->map(array_map(static fn (?string $cell): string => (string)$cell, $row));
            if ($mapped === null || $mapped['type'] !== 'Text') {
                // Skip malformed rows and non-"Text" catalogue entries (audio, etc.)
                // to keep the fixture focused on the faceting story.
                ++$skipped;
                continue;
            }

            $batch[] = array_merge($mapped, [
                'pid' => $pid,
                'tstamp' => $now,
                'crdate' => $now,
                'sorting' => 0,
            ]);
            ++$imported;
            $io->progressAdvance();

            if (count($batch) >= self::BATCH_SIZE) {
                $this->insertBatch($connection, $batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->insertBatch($connection, $batch);
        }

        fclose($handle);
        $io->progressFinish();

        $io->success(sprintf('Imported %d books into pid %d (skipped %d non-Text/unparsable rows).', $imported, $pid, $skipped));

        return Command::SUCCESS;
    }

    /**
     * @param array<int, array<string, int|string>> $batch
     */
    private function insertBatch(Connection $connection, array $batch): void
    {
        $connection->bulkInsert('tx_latchfixture_book', $batch, array_keys($batch[0]));
    }

    private function download(string $targetFile, SymfonyStyle $io): bool
    {
        $sourceUrl = 'https://www.gutenberg.org/cache/epub/feeds/pg_catalog.csv';
        $targetDir = dirname($targetFile);
        if (!is_dir($targetDir)) {
            // Throws on failure; the command's error handler reports it.
            GeneralUtility::mkdir_deep($targetDir);
        }

        $content = GeneralUtility::getUrl($sourceUrl);
        if ($content === false) {
            return false;
        }

        return file_put_contents($targetFile, $content) !== false;
    }
}
