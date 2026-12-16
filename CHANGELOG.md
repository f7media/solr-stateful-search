# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
What counts as public API is listed in the manual's Architecture chapter.

## [1.0.0] - 2027-01-13

First public release.

### Added

- POST-based rendering of every EXT:solr facet type (options, single and
  toggle options, prefix-grouped options, hierarchy, rootline, numeric
  range, date range), sorting, pagination, results per page and
  active-filter removal, as a counterpart to each of EXT:solr's own
  templates. Every interaction works without JavaScript.
- A legacy argument guard that closes the `tx_solr` GET grammar on the
  pages where the extension renders: a GET keeps only `q` and is redirected
  to the clean URL, a state POST is reduced to the fields a search form
  posts. The search form keeps the filters for a new query when EXT:solr's
  `search.keepExistingParametersForNewSearches` is on.
- An argument shape guard, on every page, that drops `tx_solr` values of a
  shape EXT:solr's controller would throw on and says so in
  `X-Latch-Legacy-Arguments: malformed`.
- An opt-in result cache keyed on the canonical search state and the routed
  request (`resultCacheLifetime`, off by default): a repeated state is
  served without Solr and without a render. It stores only states posted by
  a results plugin of the page and skips logged-in users, preview,
  workspaces, unkeyed session data and bodies it cannot key.
- An opt-in budget per client address (`settings.clientBudget`): above a
  limit of searches per interval an address gets `429`. It does not limit
  while the address TYPO3 sees is a private one, and warns instead.
- `X-Robots-Tag: noindex, follow` on result pages opened with `tx_solr[q]`
  in the URL (`settings.freeText.noindex`).
- A suggest mode for free text: a term searches only when it comes with a
  suggestion token from the extension's autocomplete or every word of it is
  in the index; `open` mode is the default. A dropped term is shown to the
  visitor.
- Opt-in permalinks: a stable, cHash-protected URL for one search state,
  with a readable slug in front of a key derived from the state
  (`typo3-blog-2025-k3x9qa`), size limits, a garbage-collection command and
  an optional route-enhancer mapping. The slug carries the query term only
  when every word of it is in the index.
- A scoped autocomplete endpoint on the search page URL, replacing
  EXT:solr's crawlable suggest page type.
- PSR-14 events: `BeforeSearchRequestIsHandledEvent` (admission control,
  also for GETs that cost a search), `ShouldCacheSearchResultEvent`,
  `ModifyResultCacheKeyEvent`, `ModifyAllowedQueryArgumentsEvent`,
  `FreeTextTermRejectedEvent` and `SearchArgumentsStrippedEvent`.
- A client module (vanilla ESM, no framework) that re-posts the same forms
  and swaps the rendered regions.
- Theming through `--latch-*` CSS custom properties over a zero-specificity
  base layout, on top of EXT:solr 14's Bootstrap 5 classes.
- `solr-stateful-search:seamgate`, which checks that every facet value
  round-trips as a filter against a live index, and
  `solr-stateful-search:permalink:gc`.
- A search page under a renamed EXT:solr plugin namespace refuses to render
  rather than run unprotected.
