.. include:: /Includes.rst.txt

.. _known-limitations:

==================
Known limitations
==================

.. _known-limitations-seo:

Facets are no longer crawlable
================================

This is the intended effect of :ref:`introduction-approach`, not a defect,
but it needs to be a deliberate decision for every site that adopts this
extension: search engines stop discovering and indexing individual filter
combinations once a page's guard is active. See
:ref:`configuration-rollout-seo` for how to check and sign this off before
rolling out to a production page, and :ref:`permalinks` for the supported
way to keep specific, chosen combinations indexable and linkable.

.. _known-limitations-url-state:

The browser URL does not change while filtering
===================================================

Because facet interactions are POST requests, not navigations, the
address bar keeps showing the search page's plain URL regardless of which
filters are active. Two consequences follow, both accepted as a trade-off
for closing the link graph:

- **Back-navigation** returns to whatever the browser cached for that URL,
  not necessarily to the filter state that was on screen — there is no
  history entry per filter interaction to go back to.
- **Bookmarks and copied links** capture only the plain search page, never a
  specific filter combination.

:ref:`permalinks` is the supported way to get a shareable, bookmarkable URL
for one specific state, minted deliberately rather than derived
automatically from browsing.

Sites that use a page-transition library (Barba, PJAX and the like) have to
keep it away from pages carrying ``[data-latch-root]``: a filtered state comes
back on "back" only through a real history entry, which a transition library
replaces with its own navigation. Excluding the search page in the library's
``prevent`` rule is enough.

.. _known-limitations-cache-content-element:

The result cache needs the plugin as a content element
======================================================

With the result cache on, a state is cached only when its form names a
results plugin that is a visible content element on the page
(:ref:`architecture-plugin-id`). A search rendered from TypoScript alone,
without a ``tt_content`` record, works and is never cached.

.. _known-limitations-full-page-refetch:

A full render per interaction
================================

Every facet click, sort change, page change or search still triggers a
complete server-side render of the search response, whether it arrives as a
full page load (no JavaScript) or as a background request the client module
issues and then applies only the changed regions from
(:ref:`templates-client`). The extension does not ship a fragment-only or
JSON representation that would transfer less than a full render — see
:ref:`hardening-whole-page-cache` for how the result cache bounds the *Solr
and rendering* cost of a repeated interaction; it does not reduce the
transfer size of any individual response.

.. _known-limitations-suggest-gate:

Free text in suggest mode rejects real input
=============================================

In ``suggest`` free-text mode (:ref:`configuration-free-text-mode`, an
opt-in; the default is ``open``), a query term is only searched if it was offered by this
extension's own autocomplete or is a word the Solr ``spell`` vocabulary
contains verbatim. This deliberately rejects some real, legitimate input: a
multi-word phrase typed and submitted without ever opening the suggestion
list, a hyphenated name, a DOI, or any term that exists in the content but
not as an exact indexed word. The results template says so when it happens
(``results.droppedTerm``; the term is available to site templates as
``state.droppedQ``), so a visitor sees why the results ignore their word.
Switch to ``open`` mode (:ref:`configuration-free-text-mode`) for a search
where this is not an acceptable trade-off; there is no partial or per-page
setting between the two modes.

.. _known-limitations-cache-growth:

The result cache grows until garbage collection runs
=======================================================

The result cache bounds the *cost per state*, not the *number of states*.
A crawler that never repeats a state gets no benefit from it and leaves one
row per request behind; the default database backend removes those rows
only when the caching framework's garbage collection task runs or the
``pages`` cache group is flushed. The scheduler task is therefore a
requirement, a bounded backend (Redis with ``maxmemory``) the better
choice, and a per-client budget through the :term:`admission` event the way to stop
a crawler creating states at all — see :ref:`hardening-cache-growth`.

.. _known-limitations-plugin-namespace:

The plugin namespace must stay ``tx_solr``
=============================================

EXT:solr lets a site rename its request namespace
(``plugin.tx_solr.view.pluginNamespace``). This extension does not follow
such a rename: the legacy argument guard, the free-text guard, the result
cache key and the permalinks all read the search arguments under
``tx_solr``. Under another namespace every one of them would see an empty
state — the guard would let everything pass, and every filter combination of
the page would share a single result-cache entry, so the first visitor's
render would be served to all. Rather than run in that condition, the
``latch:searchState`` ViewHelper refuses to render the search page and names
the configured namespace in its exception. Keep the default.

.. _known-limitations-internal-middleware:

Dependence on `@internal` core middleware identifiers
==========================================================

This extension's middleware stack (:ref:`hardening`, and the source of
``Configuration/RequestMiddlewares.php``) is ordered relative to two TYPO3
core middlewares — ``typo3/cms-frontend/prepare-tsfe-rendering`` and
``typo3/cms-frontend/csp-headers`` — that TYPO3 14.3 marks ``@internal``.
There is currently no public, guaranteed anchor for "after site, language
and routing are resolved" or "inside CSP header handling" to depend on
instead. A functional test in this extension's own test suite resolves the
full middleware stack and asserts the expected order on every run, so that a
future core change that breaks this assumption is caught as a failing test
rather than as a silent misordering in production.

.. _known-limitations-solr-quirks:

EXT:solr 14 quirks encountered
=================================

The following are properties of the installed EXT:solr version, observed
and worked around while building this extension, not properties of this
extension itself. They are listed here so that an unexpected observation
during evaluation is not mistaken for a bug in this package:

- Facet labels are cObjects, not plain strings: a translated label takes
  ``label = TEXT`` plus ``label.data = LLL:…``, a sorting label takes
  ``label.data`` (stdWrap). A bare ``LLL:`` string is rendered literally.
- Wrapping the ``solr_pi_results`` content element in a ``COA`` (to put a
  heading above it, say) made the search page hang in the pilot; the cause
  is not traced. Put headings into a content element of their own next to
  the plugin.
- Page indexing runs as an in-process sub-request, so stateful singletons in
  site code leak between pages: a page-title provider that computes its
  title in its constructor gives every indexed page the first page's title.
  EXT:solr's ``BeforeIndexingSubRequestIsPreparedEvent`` is the place to
  reset such state.
- A language root whose base is ``/en`` is indexed as ``/en/``, which the
  core's ``SiteBaseRedirectResolver`` answers with ``307``; EXT:solr logs only
  statuses of 400 and above, so the page silently stays unindexed. Give the
  language base a trailing slash.
- The default ``additionalWhereClause`` of the ``pages`` indexing
  configuration (doktype 1 and 7) drops custom doktypes without a notice.
- Translations are queued as index items of their own, so an exclusion by
  ``uid NOT IN (…)`` needs the ``l10n_parent`` as well.
- A ``ContentObjectRenderer`` created by EXT:solr's own facet-label
  rendering (``renderingInstruction`` labels) relies on the
  ``$GLOBALS['TYPO3_REQUEST']`` fallback that TYPO3 14 deprecates (and v15
  removes) when it is built outside a real frontend request — relevant for
  any in-process caller such as this extension's own seam-gate command,
  which supplies a request explicitly to avoid the deprecation.
- EXT:solr's date-range decoder raises an error, rather than failing softly,
  on an unparseable date filter value.
- ``NumericRangeFacetParser`` reports a bound that was never requested as
  the float ``0.0`` rather than ``null``, which would render as a literal
  ``value="0"`` if passed through into a form field uncritically.
- The vendor grouping pagination partial (``GroupItemPaginateViewHelper``)
  renders its own ``tx_solr[groupPage]`` link template even when the caller
  never inserts a link for it.
- ``plugin.tx_solr.search.results.maxPaginatorLinks`` defaults to ``0``,
  which renders one pagination link per result page — worth setting
  explicitly regardless of this extension, see
  :ref:`configuration-recommendations`.

.. _known-limitations-grouping:

Grouping pagination is not supported
=======================================

EXT:solr's result grouping feature ships with its own, separate pagination
(paging within one group's results) commented out in the vendor templates by
default, and this extension does not currently provide a POST-based
counterpart for it. A site using result grouping should verify its specific
configuration against this extension's rendering before relying on
group-level pagination.
