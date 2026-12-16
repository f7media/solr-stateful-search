<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\State;

use F7Media\SolrStatefulSearch\Http\Protocol;

/**
 * Reduces a search state to one canonical string, so equivalent states share a cache entry.
 *
 * Two requests that mean the same search must produce the same key, or the cache does nothing for
 * the case it exists to handle: a facet list clicked in a different order. `author:A` then
 * `journal:B` and `journal:B` then `author:A` are the same query.
 *
 * The rule in both directions: two states may share a canonical form only if EXT:solr renders
 * them identically. So only what the vendor provably treats as equal is merged:
 *
 *  - filters are grouped by facet, de-duplicated and sorted ({@see FilterGrammar}); entries the
 *    vendor ignores (no colon) are dropped,
 *  - `page` and `resultsPerPage` compare as integers when numeric ("01" = "1"); an absent `page`
 *    stays distinct from `page=1`, because EXT:solr records the used page as given,
 *  - `q` and `sort` are kept verbatim: an absent `q` and `q=''` are different searches (initial
 *    search versus empty query), and sort strings go to Solr unchanged,
 *  - only the arguments a search form posts ({@see Protocol::POST_ARGUMENTS}) take part. The result
 *    cache refuses to store a state carrying anything else, so a dropped key can never make two
 *    different renders share an entry. It also refuses a state whose values have a shape the
 *    vendor controller cannot take ({@see sanitize()}, shared with the middleware that drops them).
 *
 * Permalink slugs need exactly this — the same state must always mint the same slug — which is
 * why it is a service rather than a private method on the cache middleware.
 *
 * @internal
 */
final class SearchStateCanonicalizer
{
    private const array NUMERIC_ARGUMENTS = ['page', 'resultsPerPage'];

    private const array STRING_ARGUMENTS = ['q', 'sort'];

    /**
     * @param array<array-key, mixed> $arguments The `tx_solr` argument array
     */
    public function canonicalize(array $arguments, int $pageId, int $languageId, int $pluginId): string
    {
        return json_encode([
            'page_id' => $pageId,
            'language_id' => $languageId,
            // A string, as in every key minted so far: changing the type would change every hash.
            'plugin_id' => (string)$pluginId,
            'args' => $this->normalize($arguments),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Whether $arguments carries anything besides the arguments a search form posts.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function hasForeignArguments(array $arguments): bool
    {
        return array_diff(array_map('strval', array_keys($arguments)), Protocol::POST_ARGUMENTS) !== [];
    }

    /**
     * Separates the arguments EXT:solr's SearchController can take from the keys whose shape it
     * cannot: `q` and `sort` must be strings, `page` and `resultsPerPage` scalars, `filter` an
     * array of strings. The vendor calls trim(), preg_match() and rawurldecode() on them and
     * throws a TypeError on anything else — an uncaught 500 for `tx_solr[q][]=x`. A malformed
     * `filter` entry is dropped alone, a malformed scalar together with its key. Keys outside
     * {@see Protocol::POST_ARGUMENTS} pass untouched: whether they may be there is the guard's
     * question ({@see hasForeignArguments()}), not one of shape.
     *
     * @param array<array-key, mixed> $arguments The `tx_solr` argument array
     * @return array{0: array<array-key, mixed>, 1: list<string>} The arguments without the malformed ones, and the keys touched.
     */
    public function sanitize(array $arguments): array
    {
        $dropped = [];

        foreach (self::STRING_ARGUMENTS as $key) {
            if (array_key_exists($key, $arguments) && !is_string($arguments[$key])) {
                unset($arguments[$key]);
                $dropped[] = $key;
            }
        }

        foreach (self::NUMERIC_ARGUMENTS as $key) {
            if (array_key_exists($key, $arguments) && !is_scalar($arguments[$key])) {
                unset($arguments[$key]);
                $dropped[] = $key;
            }
        }

        if (array_key_exists('filter', $arguments)) {
            $filter = $arguments['filter'];
            if (!is_array($filter)) {
                unset($arguments['filter']);
                $dropped[] = 'filter';
            } else {
                $strings = array_values(array_filter($filter, 'is_string'));
                if (count($strings) !== count($filter)) {
                    $arguments['filter'] = $strings;
                    $dropped[] = 'filter';
                }
            }
        }

        return [$arguments, $dropped];
    }

    /**
     * Whether {@see sanitize()} would leave $arguments as they are.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function isWellFormed(array $arguments): bool
    {
        return $this->sanitize($arguments)[1] === [];
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @return array<string, mixed>
     */
    private function normalize(array $arguments): array
    {
        $normalized = [];

        foreach (Protocol::POST_ARGUMENTS as $key) {
            if (!array_key_exists($key, $arguments)) {
                continue;
            }

            $value = $arguments[$key];

            $normalized[$key] = match (true) {
                $key === 'filter' => FilterGrammar::group(is_array($value) ? $value : []),
                in_array($key, self::NUMERIC_ARGUMENTS, true) && is_numeric($value) => (string)(int)$value,
                is_scalar($value) => (string)$value,
                // Arrays where a scalar belongs: the result cache refuses them ({@see isWellFormed()});
                // kept as-is here so a stray one can never collide with a well-formed state.
                default => $value,
            };
        }

        ksort($normalized);

        return $normalized;
    }
}
