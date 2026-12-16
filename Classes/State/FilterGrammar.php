<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\State;

/**
 * EXT:solr's filter argument grammar: a flat list of `facetName:value` strings.
 *
 * One place for both directions, so the forms, the cache key and permalinks cannot disagree about
 * what a filter is. Parsing follows EXT:solr's `UrlFacetContainer`: only the first colon separates
 * name from value (a value may contain colons), and an entry without a colon is not a filter.
 *
 * @internal
 */
final class FilterGrammar
{
    /**
     * @param array<array-key, list<string>> $grouped Facet name → values.
     * @return list<string>
     */
    public static function flatten(array $grouped): array
    {
        $flat = [];

        foreach ($grouped as $name => $values) {
            foreach ($values as $value) {
                $flat[] = $name . ':' . $value;
            }
        }

        return $flat;
    }

    /**
     * Groups a flat filter list by facet name, values de-duplicated and sorted, names sorted.
     * Entries EXT:solr would ignore — non-strings, no colon, empty name — are dropped.
     *
     * @param array<array-key, mixed> $flat
     * @return array<string, list<string>>
     */
    public static function group(array $flat): array
    {
        $grouped = [];

        foreach ($flat as $entry) {
            if (!is_string($entry) || !str_contains($entry, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $entry, 2);

            if ($name === '') {
                continue;
            }

            $grouped[$name][] = $value;
        }

        foreach ($grouped as $name => $values) {
            $unique = array_values(array_unique($values));
            sort($unique, SORT_STRING);
            $grouped[$name] = $unique;
        }

        ksort($grouped, SORT_STRING);

        return $grouped;
    }
}
