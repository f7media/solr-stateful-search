<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Permalink;

use F7Media\SolrStatefulSearch\Configuration\SearchSettings;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Search\FreeTextVocabulary;
use F7Media\SolrStatefulSearch\Search\PluginConfigurationFactory;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * The public URL of a permalink: the search page with `latch_p=<slug>`.
 *
 * ## The slug
 *
 * `<text>-<key>` — `typo3-blog-2025-k3x9qa` — or the key alone: when `settings.permalinks.slug`
 * is `hash`, or when the state has nothing readable. The key ({@see PermalinkKey}) identifies the
 * row; the text ({@see PermalinkTextBuilder}) is derived from the row here, every time, and never
 * stored.
 *
 * ## What the text may publish
 *
 * A URL on the site's own domain is a publication. Facet values come from the index. The term is
 * what someone typed — any token holder can mint — so it joins the text only when every word of
 * it is in the index vocabulary ({@see FreeTextVocabulary}), in free-text mode `open` as much as
 * in `suggest`: the search policy decides what the permalink *searches* (the stored state keeps
 * the full term), the vocabulary decides what its address *says*. Checked here rather than at
 * minting time for the same reason the facet types are: the text is a function of the state and
 * of live configuration, never of a stored decision, so a vocabulary that changes changes the
 * canonical URL, and a link built before is redirected once like any other non-canonical text.
 *
 * ## Routing
 *
 * Built by the site router. `latch_p` is deliberately outside the cHash-excluded `tx_solr`
 * namespace, so as a query parameter it carries a cHash: each permalink is one page-cache entry
 * of its own and a hand-typed `?latch_p=` without a valid cHash is a 404 before this extension is
 * asked. A site that prefers `/search/s/<slug>` maps `latch_p` with a route enhancer and marks the
 * variable `static`, which drops the cHash from the path; the resolver reads the slug from the
 * routing arguments either way, and the key's UNIQUE column plays the role the cHash played.
 *
 * @internal
 */
final class PermalinkUriBuilder
{
    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly PermalinkTextBuilder $textBuilder,
        private readonly PluginConfigurationFactory $configurationFactory,
        private readonly FreeTextVocabulary $vocabulary,
    ) {
    }

    public function build(Permalink $permalink, ServerRequestInterface $request): string
    {
        $site = $this->siteFinder->getSiteByIdentifier($permalink->site);

        return (string)$site->getRouter()->generateUri($permalink->pageId, [
            Protocol::PERMALINK_PARAMETER => $this->slug($permalink, $request),
            '_language' => $permalink->languageId,
        ]);
    }

    /**
     * The canonical value of `latch_p` for this permalink on this site: `<text>-<key>` or the key.
     */
    public function slug(Permalink $permalink, ServerRequestInterface $request): string
    {
        $text = $this->text($permalink, $request);

        return $text === '' ? $permalink->key : $text . '-' . $permalink->key;
    }

    /**
     * The readable text for this permalink, '' when the slug is the key alone.
     */
    public function text(Permalink $permalink, ServerRequestInterface $request): string
    {
        $settings = SearchSettings::fromRequest($request);

        if ($settings->permalinkSlug !== SearchSettings::SLUG_SPEAKING
            || $permalink->state === null
        ) {
            return '';
        }

        $arguments = $permalink->state;
        $term = $arguments['q'] ?? null;
        if (is_string($term) && $term !== '' && !$this->vocabulary->admits($request, $permalink->pluginId, $term)) {
            unset($arguments['q']);
        }

        return $this->textBuilder->build($arguments, $this->facetTypes($request, $permalink), $settings->permalinkSlugFacets);
    }

    /**
     * Facet name → type from the page's EXT:solr configuration, for the plugin the permalink was
     * minted on. Empty when the configuration cannot be read: the text then carries the term only.
     *
     * @return array<string, string>
     */
    private function facetTypes(ServerRequestInterface $request, Permalink $permalink): array
    {
        try {
            $facets = $this->configurationFactory->forPlugin($request, $permalink->pageId, $permalink->pluginId)->getSearchFacetingFacets();
        } catch (\Throwable) {
            return [];
        }

        $types = [];
        foreach ($facets as $name => $configuration) {
            if (is_array($configuration)) {
                $types[rtrim((string)$name, '.')] = is_string($configuration['type'] ?? null) ? $configuration['type'] : '';
            }
        }

        return $types;
    }
}
