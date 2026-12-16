.. include:: /Includes.rst.txt

.. _configuration:

=============
Configuration
=============

Configuration comes from two places. Per-page TypoScript settings
(``plugin.tx_solrstatefulsearch``) can differ between pages of one site and
follow a rollout; instance-wide extension configuration
(*Admin Tools > Settings > Extension Configuration*) applies to every site on
the installation.

.. _configuration-typoscript:

TypoScript settings
====================

All of the following live under ``plugin.tx_solrstatefulsearch``. Constants
are defined in the extension's Set and can be overridden the usual way, from
a site's own TypoScript or from a further Set.

.. _configuration-rendering-enable:

``rendering.enable``
---------------------

:Type: boolean (``0``/``1``)
:Default: ``0``

Master switch for this extension's Fluid rendering. Registers the
extension's ``templateRootPaths``/``partialRootPaths``/``layoutRootPaths`` at
index 30 (see :ref:`templates-rootpaths`) and switches the legacy-argument
guard's condition on. Off by default, so activating the Set changes nothing
until a site opts in — either here for every page, or per page via
``rendering.pages`` below.

.. _configuration-rendering-pages:

``rendering.pages``
---------------------

:Type: comma-separated list of page UIDs
:Default: ``0``

Rolls rendering out to specific pages, independently of
``rendering.enable``. The default is the literal page UID ``0`` rather than
an empty list, because the underlying TypoScript condition is
``page["uid"] in [{$...pages}]``: an empty list is a syntax error, while
``0`` is a UID no real page has, so the condition is always well-formed. Set
it from the site's own TypoScript, not by editing the extension.

.. _configuration-faceting-limit:

``faceting.limit``
---------------------

:Type: integer
:Default: ``100``

How many options Solr computes and returns per facet (``search.faceting.limit``
in EXT:solr's own terms). Set explicitly rather than inherited, because
EXT:solr's effective default depends on which of its own constants happen to
be in scope on a given page — leaving it implicit would make the option list
length depend on unrelated TypoScript. With facet options no longer being
links, a longer list costs transfer size, not a crawlable combination space,
so the default is kept generous.

.. _configuration-faceting-display-limit:

``faceting.displayLimit``
----------------------------

:Type: integer
:Default: ``10``

How many options are shown before the facet's "show more" disclosure. Purely
cosmetic — it does not change what Solr computes, only how the already
computed options are split between the visible list and the nested
``<details>`` (:ref:`templates-optionlist`).

.. _configuration-suggest-keep-legacy-endpoint:

``suggest.keepLegacyEndpoint``
---------------------------------

:Type: boolean (``0``/``1``)
:Default: ``0``

EXT:solr's own autocomplete endpoint (``tx_solr_suggest``, ``typeNum``
7384) is a crawlable ``GET`` request and, left running, reopens a smaller
version of the exact problem this extension closes for facets: an
enumerable, uncached, live-Solr-query-per-request surface. The default
(``0``) empties that page type site-wide so that it answers a constant
``{"suggestions":[]}`` instead of querying Solr — it is not deleted outright,
because deleting a TYPO3 page-type object makes it answer with a 500-error
page instead, which is worse than a closed endpoint for existing bookmarks
and crawler retries. This is the one part of the rollout that cannot be
staged per page — the page type applies site-wide — so set this to ``1`` to
defer the removal while some pages still rely on the vendor endpoint during a
gradual migration, and switch it back to ``0`` once every page has been
migrated.

.. _configuration-free-text-mode:

``settings.freeText.mode``
------------------------------

:Type: ``open`` or ``suggest``
:Default: ``open``

Controls the free-text guard (``tx_solr[q]``) on pages this extension
renders. Like the guard, the setting only takes effect on a page where the
new rendering is active; a page that still renders EXT:solr's own form stays
``open`` whatever the constant says, so a staged rollout never drops a
visitor's query on a page nobody has looked at yet.

``open``
   No restriction; any query string is searched, exactly as EXT:solr does by
   default. This is the default: a fresh install must not silently drop
   phrases, DOIs or hyphenated names. What it leaves open is a documented
   risk: an arbitrary free-text query is, structurally, as enumerable as an
   arbitrary filter combination, and each one runs a search
   (:ref:`introduction-threat-model`).

``suggest``
   A free-text term is only searched if it either carries a :term:`suggestion token`
   minted by this extension's own autocomplete for that exact term, or is a
   word the Solr ``spell`` vocabulary actually contains. A term that
   satisfies neither is **dropped**, not rejected with an error: the search
   runs without it, `X-Latch-Free-Text: dropped` is sent, the results template
   tells the visitor (``results.droppedTerm``, the term reaches site templates
   as ``state.droppedQ``), and :ref:`events-free-text-term-rejected` is
   dispatched for logging. This
   closes the same kind of unbounded surface as the facets, at the cost of
   rejecting real words, phrases, DOIs and other tokens the index does not
   carry verbatim (:ref:`known-limitations-suggest-gate`). The hardening to
   switch on when free-text enumeration shows up in the logs.

Any other value — a typo, a different case — reads as ``suggest`` and is
logged as a warning on every request that carries a query, until it is
fixed. An explicit ``open`` (or no value at all) is the only way to open the
gate; a typo must not remove a gate a site configured.

.. _configuration-free-text-noindex:

``settings.freeText.noindex``
------------------------------

:Type: boolean (``0``/``1``)
:Default: ``1``

A GET with ``tx_solr[q]`` is the one deep link the guard keeps, and every
term makes a URL of its own. With ``1``, such a response carries
``X-Robots-Tag: noindex, follow``, so a search engine does not index one
result page per term somebody linked to. A permalink carries no such header
and stays indexable. Like the free-text mode, the setting only takes effect
on a page where the new rendering is active.

.. _configuration-client-budget:

``settings.clientBudget``
--------------------------

:Type: ``enabled`` (boolean), ``limit`` (requests), ``interval`` (seconds)
:Default: ``enabled = 0``, ``limit = 60``, ``interval = 60``

A budget of searches per client address; beyond it the address gets ``429``.
What it counts, what it needs behind a proxy and what it cannot bound is in
:ref:`hardening-client-budget`. A ``limit`` or ``interval`` that is not a
positive number reads as its default.

.. _configuration-permalinks-enable:

``settings.permalinks.enable``
----------------------------------

:Type: boolean (``0``/``1``)
:Default: ``0``

Turns on the "link to this search" permalink feature (:ref:`permalinks`).
Off by default because every distinct shared state is a database row;
turning it on is a deliberate per-site decision, and the garbage-collection
command should be scheduled once it is on.

.. _configuration-permalinks-slug:

``settings.permalinks.slug``
----------------------------------

:Type: string, ``speaking`` or ``hash``
:Default: ``speaking``

What a permalink's slug looks like (:ref:`permalinks-url`). ``speaking``
puts the readable text of the state — the term and the facet values — in
front of the key: ``/search/s/typo3-blog-2025-k3x9qa``. ``hash`` hands out
the key alone: ``/search/s/k3x9qa``. The key identifies the state in both
modes, so switching the mode changes what new links look like and redirects
existing ones once; nothing stops resolving.

Readable slugs publish the state in URLs, referrers and logs. Facet values
come from the index and are public already; in free-text mode ``open`` the
term is whatever a visitor typed, which is the case to choose ``hash`` for.

.. _configuration-permalinks-slug-facets:

``settings.permalinks.slug.facets``
------------------------------------------

:Type: comma-separated facet names
:Default: empty

Facets whose values appear in a speaking slug. Empty means every facet of
type ``options`` or ``queryGroup``; range and hierarchy facets are skipped
because their values are not readable. A list replaces that rule — name
the facets that should appear, and leave out any that should never reach a
URL, an author facet for instance:

.. code-block:: typoscript

   plugin.tx_solrstatefulsearch.settings.permalinks.slug.facets = type, category, year

.. _configuration-legacy-arguments:

``settings.legacyArguments.guard``
--------------------------------------

:Type: boolean (``0``/``1``)
:Default: ``1``

Whether the legacy-argument guard is active
(:ref:`introduction-approach`). On by default: a migrated page's own facet,
sorting and paging controls are POST forms already, so the guard only
affects inbound legacy ``tx_solr`` URLs, which it answers with a redirect to
the clean page. The guard is only ever reachable on a page that also has the
new rendering active — the extension's own TypoScript makes that condition
structural, not merely documented, precisely to prevent a guard on a page
that still renders the vendor ``<a href>`` links, where it would redirect
away every facet click. Set it to ``0`` to roll a page out in two steps:
new rendering first, closing the grammar once its inbound links have been
checked (:ref:`configuration-rollout`).

.. _configuration-legacy-arguments-redirect-status:

``settings.legacyArguments.redirectStatus``
-----------------------------------------------

:Type: HTTP status code (``301``, ``302``, ``303``, ``307`` or ``308``)
:Default: ``302``

The status used when the guard redirects a GET request to its cleaned URL.
``302`` (temporary) is the default deliberately: ``301`` is cached
aggressively and indefinitely by browsers, which makes a rollout mistake
hard to reverse. Move to a permanent redirect only once the rollout is
final and stable.

.. _configuration-extconf:

Extension configuration
=========================

Set under *Admin Tools > Settings > Extension Configuration >
solr_stateful_search*, or in ``config/system/additional.php`` /
``$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['solr_stateful_search']``.

.. _configuration-result-cache-lifetime:

``resultCacheLifetime``
---------------------------

:Type: integer (seconds)
:Default: ``0`` (off)

How long a rendered search result is served from the result cache for the
same :term:`canonical state`. ``0`` switches the cache off: nothing is
stored and no response carries ``X-Latch-Cache``.

Switching it on is two steps that belong together, because the default
database backend deletes nothing on its own
(:ref:`hardening-cache-growth`):

#. Schedule the caching framework's garbage collection for the cache
   ``solr_stateful_search_results``, or give the cache a backend with a
   memory limit.
#. Set a lifetime; ``300`` is a reasonable start.

What the cache is worth and when it is worth nothing:
:ref:`introduction-caching-argument`.

.. _configuration-rollout:

Rollout
========

Because both the rendering switch and the legacy-argument guard are
independent, per-page settings, a rollout can — and should — proceed in
stages rather than as one site-wide cut-over:

#. **Enable rendering on one page.** Add the page's UID to
   ``rendering.pages`` (or set an override just for that page). The page now
   renders POST forms instead of facet links, and the legacy-argument guard
   closes its old GET grammar: a request carrying ``tx_solr[filter]`` etc.
   is redirected to the clean page, so inbound legacy links and bookmarks
   land on the unfiltered search rather than breaking. Compare the visual
   result against the previous rendering.
#. **Or in two steps:** set ``settings.legacyArguments.guard = 0`` first,
   so the legacy GET grammar keeps working untouched on the migrated page
   while its inbound links are checked (see the SEO note below), and set it
   back to ``1`` once the new rendering has been signed off.
#. **Widen the page list**, page by page, repeating the two steps above,
   until every search page has been migrated.
#. **Switch to the site-wide ``rendering.enable = 1``** once every page that
   needs it has been migrated individually, to simplify the configuration
   going forward. This step is optional — a permanent, explicit page list is
   equally valid.
#. Once every page that used EXT:solr's own autocomplete has been migrated,
   turn off ``suggest.keepLegacyEndpoint`` (or leave it at its default
   ``0``, which already does this) to close the vendor suggest endpoint.

.. _configuration-rollout-seo:

SEO sign-off
--------------

Closing the :term:`legacy grammar` has a real, intended consequence for search
engines: **facet landing pages stop being crawlable and, over time, stop
being indexed.** For a catalogue or archive whose findability strategy does
not rely on individual filter combinations being indexed, this is the whole
point. For a site whose SEO strategy is built around indexed facet
combinations (a common pattern in e-commerce), it is a real trade-off that
needs a deliberate decision, not something to discover after the fact.

Before enabling the guard on a page in production:

- Check Google Search Console (or the equivalent for the search engines that
  matter to the site) for indexed URLs containing ``tx_solr[filter]`` or
  similar, on the pages about to be migrated.
- Decide, with whoever owns SEO for the site, whether any of those
  combinations need to stay indexable — if so, mint a permalink
  (:ref:`permalinks`) for each one and link to it explicitly (a "shop by
  category" navigation, for example), rather than relying on the facet UI
  itself to be crawlable.
- Revisit Search Console some weeks after the guard goes live to confirm the
  expected drop in indexed filter URLs, rather than an unexpected drop in
  overall organic traffic.

.. _configuration-recommendations:

Related EXT:solr setting worth reviewing
==========================================

EXT:solr's own ``plugin.tx_solr.search.results.maxPaginatorLinks`` defaults
to ``0``, which renders one pagination link per result page. On a result set
of any size that produces a very long — and, before this extension, fully
crawlable — pagination link list. It is worth setting explicitly (EXT:solr's
own documentation covers its meaning) regardless of whether this extension
is installed, but especially so given how central pagination is to the
combinatorial surface this extension closes.
