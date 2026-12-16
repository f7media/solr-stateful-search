<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

/**
 * The stats of one numeric field in a Solr response: bounds, and how many documents carry it.
 *
 * @internal
 */
final readonly class FieldStats
{
    private function __construct(
        public float $min,
        public float $max,
        public int $count,
    ) {
    }

    /**
     * From a decoded `stats` response; null when the field has no numeric bounds in it.
     */
    public static function fromResponse(mixed $decoded, string $field): ?self
    {
        $stats = is_array($decoded) ? ($decoded['stats']['stats_fields'][$field] ?? null) : null;

        if (!is_array($stats) || !is_numeric($stats['min'] ?? null) || !is_numeric($stats['max'] ?? null)) {
            return null;
        }

        return new self((float)$stats['min'], (float)$stats['max'], is_numeric($stats['count'] ?? null) ? (int)$stats['count'] : 0);
    }
}
