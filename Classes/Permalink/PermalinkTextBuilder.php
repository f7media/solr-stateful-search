<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Permalink;

use F7Media\SolrStatefulSearch\State\FilterGrammar;

/**
 * The readable part of a speaking permalink: `typo3-blog-2025` in `/search/s/typo3-blog-2025-k3x9qa`.
 *
 * Decoration, not identity. The key after it ({@see PermalinkKey::derive()}) identifies the
 * state; the text is derived from the stored state every time a URL is built and is never
 * stored, so a change to these rules changes what a link looks like and nothing about what it
 * resolves to. Two states may share a text ("Größe" and "Groesse" as terms) and a state may lose
 * its text entirely (a term in a script the transliteration does not cover); both are fine,
 * because the key still tells them apart.
 *
 * ## Composition
 *
 * The term first, because it is what people remember, then the filter values in the canonical
 * order of {@see FilterGrammar::group()} — facets by name, values sorted within a facet — so the
 * text does not depend on the order the visitor clicked. Sorting never appears. Each part goes
 * through TYPO3's slug rules ({@see SlugSanitizer}), empty parts and repeats are dropped (a term
 * "TYPO3" with the category "TYPO3" reads `typo3`, not `typo3-typo3`), and the whole is cut at
 * {@see MAX_LENGTH} on a hyphen.
 *
 * ## Which facets
 *
 * Only values people can read: facets of type `options` (EXT:solr's default) and `queryGroup`.
 * Range facets carry `202501010000-202512312359`, hierarchy facets carry `1-E/E201/`; both are
 * skipped, and stay in the state. A site can name the facets itself
 * (`settings.permalinks.slug.facets`), which then replaces the type rule.
 *
 * @phpstan-import-type StoredState from Permalink
 *
 * @internal
 */
final class PermalinkTextBuilder
{
    public const int MAX_LENGTH = 60;

    private const array READABLE_FACET_TYPES = ['options', 'queryGroup'];

    public function __construct(
        private readonly SlugSanitizer $sanitizer,
    ) {
    }

    /**
     * @param StoredState $arguments A permalink's stored state.
     * @param array<string, string> $facetTypes Facet name → EXT:solr facet type; an absent or empty
     *        type is `options`. A facet absent from this map is unknown to the page and is skipped.
     * @param list<string> $facets Facet names whose values contribute; empty = every readable type.
     */
    public function build(array $arguments, array $facetTypes, array $facets = []): string
    {
        $parts = [];

        if (($arguments['q'] ?? '') !== '') {
            $parts[] = $arguments['q'];
        }

        foreach (FilterGrammar::group($arguments['filter'] ?? []) as $name => $values) {
            if (!$this->contributes($name, $facetTypes, $facets)) {
                continue;
            }
            foreach ($values as $value) {
                $parts[] = $value;
            }
        }

        $segments = [];
        foreach ($parts as $part) {
            $segment = $this->sanitizer->sanitize($part);
            if ($segment !== '' && !in_array($segment, $segments, true)) {
                $segments[] = $segment;
            }
        }

        return $this->cap(implode('-', $segments));
    }

    /**
     * @param array<string, string> $facetTypes
     * @param list<string> $facets
     */
    private function contributes(string $name, array $facetTypes, array $facets): bool
    {
        if ($facets !== []) {
            return in_array($name, $facets, true);
        }

        if (!array_key_exists($name, $facetTypes)) {
            return false;
        }

        return in_array($facetTypes[$name] === '' ? 'options' : $facetTypes[$name], self::READABLE_FACET_TYPES, true);
    }

    /**
     * Cuts on the last hyphen before the limit, so no word is torn; a single word longer than
     * the limit is cut hard.
     */
    private function cap(string $text): string
    {
        if (strlen($text) <= self::MAX_LENGTH) {
            return $text;
        }

        $cut = substr($text, 0, self::MAX_LENGTH);
        $boundary = strrpos($cut, '-');

        return rtrim($boundary !== false && $boundary > 0 ? substr($cut, 0, $boundary) : $cut, '-');
    }
}
