<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Permalink;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * @phpstan-import-type StoredState from Permalink
 *
 * @internal Not final only because tests replace it with a double.
 */
class PermalinkRepository
{
    public const string TABLE = 'tx_solrstatefulsearch_permalink';

    /**
     * Access is recorded at most once per this many seconds per permalink: a popular link would
     * otherwise write to the database on every hit, cache hits included.
     */
    public const int TOUCH_INTERVAL = 3600;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {
    }

    public function findByKey(string $key): ?Permalink
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['permalink_key' => $key])->fetchAssociative();

        return is_array($row) ? Permalink::fromRow($row) : null;
    }

    public function findByStateHash(string $stateHash): ?Permalink
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['state_hash' => $stateHash])->fetchAssociative();

        return is_array($row) ? Permalink::fromRow($row) : null;
    }

    /**
     * @param StoredState $state
     * @throws UniqueConstraintViolationException when the key or the state already exists
     */
    public function insert(
        string $key,
        string $stateHash,
        array $state,
        string $site,
        int $pageId,
        int $languageId,
        int $pluginId,
        int $now,
    ): void {
        $this->connection()->insert(self::TABLE, [
            'permalink_key' => $key,
            'state_hash' => $stateHash,
            'state' => json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'site' => $site,
            'page_id' => $pageId,
            'language_id' => $languageId,
            'plugin_id' => $pluginId,
            'created_at' => $now,
            'last_accessed' => $now,
            'access_count' => 0,
        ]);
    }

    /**
     * Records an access, unless one was recorded within {@see TOUCH_INTERVAL}. `access_count`
     * therefore counts access hours, not hits — enough to tell a live link from a dead one.
     */
    public function touch(int $uid, int $now): void
    {
        $connection = $this->connection();
        $connection->executeStatement(
            sprintf(
                'UPDATE %s SET access_count = access_count + 1, last_accessed = ? WHERE uid = ? AND last_accessed < ?',
                $connection->quoteIdentifier(self::TABLE),
            ),
            [$now, $uid, $now - self::TOUCH_INTERVAL],
            [Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT],
        );
    }

    /**
     * @return int Rows deleted.
     */
    public function deleteNotAccessedSince(int $timestamp): int
    {
        $queryBuilder = $this->connection()->createQueryBuilder();

        return (int)$queryBuilder
            ->delete(self::TABLE)
            ->where($queryBuilder->expr()->lt('last_accessed', $queryBuilder->createNamedParameter($timestamp, Connection::PARAM_INT)))
            ->executeStatement();
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}
