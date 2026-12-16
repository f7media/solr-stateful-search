<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Permalink;

/**
 * A shared search state (query, filters, sorting) bound to the site, page, language and plugin it
 * was minted on, and the key that identifies it in a URL.
 *
 * @phpstan-type StoredState array{q?: string, filter?: list<string>, sort?: string}
 *
 * @internal
 */
final readonly class Permalink
{
    /**
     * @param string $key The short identifier at the end of the permalink URL.
     * @param StoredState|null $state Null when the
     *        stored state cannot be read; such a permalink resolves like an unknown key.
     */
    public function __construct(
        public int $uid,
        public string $key,
        public string $stateHash,
        public ?array $state,
        public string $site,
        public int $pageId,
        public int $languageId,
        public int $pluginId,
        public int $createdAt,
        public int $lastAccessed,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            uid: (int)($row['uid'] ?? 0),
            key: (string)($row['permalink_key'] ?? ''),
            stateHash: (string)($row['state_hash'] ?? ''),
            state: self::decode($row['state'] ?? null),
            site: (string)($row['site'] ?? ''),
            pageId: (int)($row['page_id'] ?? 0),
            languageId: (int)($row['language_id'] ?? 0),
            pluginId: (int)($row['plugin_id'] ?? 0),
            createdAt: (int)($row['created_at'] ?? 0),
            lastAccessed: (int)($row['last_accessed'] ?? 0),
        );
    }

    /**
     * Never throws: a corrupt row must answer like an unknown key (a redirect to the plain page),
     * not with an error page for everyone following that link.
     *
     * @return StoredState|null
     */
    private static function decode(mixed $raw): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true, 8);

        if (!is_array($decoded)) {
            return null;
        }

        $state = [];
        if (isset($decoded['q'])) {
            if (!is_string($decoded['q'])) {
                return null;
            }
            $state['q'] = $decoded['q'];
        }
        if (isset($decoded['sort'])) {
            if (!is_string($decoded['sort'])) {
                return null;
            }
            $state['sort'] = $decoded['sort'];
        }
        if (isset($decoded['filter'])) {
            if (!is_array($decoded['filter']) || !array_is_list($decoded['filter'])) {
                return null;
            }
            foreach ($decoded['filter'] as $filter) {
                if (!is_string($filter)) {
                    return null;
                }
            }
            $state['filter'] = $decoded['filter'];
        }

        return $state;
    }
}
