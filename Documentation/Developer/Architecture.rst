.. include:: /Includes.rst.txt

.. _architecture:

============
Architecture
============

This chapter is for developers who maintain, extend or review the extension.
It explains how a search request travels through the code, why each part is
where it is, and which classes are a promise to sites and which are not. The
:ref:`introduction` explains the problem the design answers; this chapter
assumes it.

The extension adds no plugin of its own. EXT:solr's results plugin and its
``SearchController`` stay untouched. What this extension adds sits around
them: seven PSR-15 middlewares on the way in, Fluid templates and four
ViewHelpers on the way out, and a small client script that re-posts the same
forms.

.. _architecture-lifecycle:

Request lifecycle
=================

.. figure:: /Images/request-lifecycle.svg
   :alt: A search request passes TYPO3's page resolution, then seven middlewares of this extension, then EXT:solr and Solr. Four of the middlewares can answer on their own.
   :class: with-shadow

   The seven middlewares, outermost first. Dashed boxes are answers given
   without going further down the stack.

The order is fixed in :file:`Configuration/RequestMiddlewares.php`, and a
functional test (``MiddlewareStackTest``) resolves the real stack and asserts
it. All seven run after ``typo3/cms-frontend/prepare-tsfe-rendering``,
because before it a request carries no ``site``, ``language``, ``routing`` or
``frontend.typoscript`` attribute.

.. list-table::
   :header-rows: 1
   :widths: 5 30 65

   * - #
     - Middleware identifier
     - Responsibility
   * - 1
     - ``action-endpoint``
     - Routes endpoint actions, checks fetch metadata, fires the :term:`admission`
       event for everything that costs a search.
   * - 2
     - ``range-argument-normalizer``
     - Composes a range filter from the two fields a form without
       JavaScript posts.
   * - 3
     - ``legacy-argument-guard``
     - Closes the legacy GET grammar; reduces a :term:`state POST` to the fields
       a search form posts.
   * - 4
     - ``argument-shape-guard``
     - Drops values EXT:solr's controller would throw on, on every page.
   * - 5
     - ``permalink-resolver``
     - Injects a permalink's stored state into the request.
   * - 6
     - ``free-text-guard``
     - In ``suggest`` mode, admits a term only from a :term:`suggestion token` or the
       index vocabulary.
   * - 7
     - ``result-cache``
     - Serves a repeated state from cache; stores a miss.

Every identifier is prefixed ``f7media/solr-stateful-search/``. Sites may
order their own middlewares against them.

.. _architecture-endpoint:

1. The action endpoint
----------------------

Every endpoint action goes to the search page URL itself, told apart by
method and the ``X-Latch-Action`` header:

.. code-block:: text

   POST <page> + X-Latch-Action: search-html   normal rendering, the client swaps regions
   POST <page> + X-Latch-Action: suggest       SuggestHandler, JSON
   POST <page> + X-Latch-Action: permalink     PermalinkHandler, JSON
   POST <page> with latch_action=permalink     the same, answered with a redirect (no JavaScript)
   POST <page> with a tx_solr body             normal rendering (no JavaScript)
   GET  <page>?tx_solr[q]=…                    admission event (search-get), then pass through
   GET  <permalink>                            admission event (permalink-get), then pass through

A dedicated path would not work. After ``prepare-tsfe-rendering`` the request
has already passed the page resolver, which answers 404 for any path that is
not a routable page. A static route or a PAGE typeNum would avoid that, but
neither carries the calling page's plugin context, and a typeNum is a
crawlable GET.

An action on a page without computed TypoScript answers 404
``not-a-search-page``. A page the page cache serves without a USER_INT has no
setup, so it has no results plugin, and neither the suggest vocabulary nor the
permalink settings exist for it.

The checks run in this order:

#. **Fetch metadata.** An action needs positive same-origin evidence:
   ``Sec-Fetch-Site: same-origin``, or an ``Origin`` equal to the request's
   own scheme, host and port (``FetchMetadataCheck``). A state POST is refused
   only on positive cross-origin evidence, because some privacy proxies
   strip both headers and a plain form must keep working behind them. This
   stops other sites from using a visitor's browser against this one. It does
   not stop a scripted client, which sets any header it likes.
#. **Admission.** ``BeforeSearchRequestIsHandledEvent`` lets a rate limiter,
   a challenge or a firewall verdict refuse the request. It runs before the
   result cache, so a refusal also covers requests a cache hit would have
   answered. A GET carrying ``tx_solr`` or a permalink costs a Solr query like
   a POST does, so admission sees it too. It gets no fetch-metadata check,
   because a shared link opened from anywhere is what a permalink is for.
#. **Route.** Errors are JSON with an ``error`` member, so the client can tell
   them apart (:ref:`reference-json`).

.. _architecture-range-normalizer:

2. The range normalizer
-----------------------

A range facet needs one filter value built from two numbers. With JavaScript
the client builds it. Without JavaScript a plain form can only post the two
fields separately, and the range facet must work without JavaScript. So the
form posts ``latch_range_facet``, ``latch_range_from`` and ``latch_range_to``,
and this middleware turns them into the ``tx_solr[filter][]`` entry EXT:solr
expects.

It runs before the legacy argument guard, so the guard and the result cache
see the finished filter set.

An open bound such as "from 2020, no upper limit" cannot be expressed:
EXT:solr's ``NumericRangeUrlDecoder`` throws when either side is empty. An
open bound is therefore closed with the index bound, which the form posts as
``latch_range_min`` and ``latch_range_max``. Only the partial knows those
numbers, because resolving a facet name to its Solr field needs TypoScript
this middleware does not load. They are client input, so they are cast to
integers and clamped to Solr's ``int`` range. A bound outside that range would
be a Solr 400 and an uncaught exception in the vendor. If a bound is missing
and no index bound was posted, or both fields are empty, no filter is added.

.. _architecture-legacy-guard:

3. The legacy argument guard
----------------------------

Overriding EXT:solr's templates removes the link graph, so crawlers discover
nothing. It does not remove the URL grammar. The vendor controller keeps
reading its arguments through Extbase, which merges query parameters and the
parsed body. Any ``tx_solr[filter][]=…`` URL, and the same arguments moved
into a POST body, would still run a search. This guard closes that grammar on
the pages where it is enabled
(:ref:`configuration-legacy-arguments`).

**GET: an allowlist.** A GET keeps only ``q`` plus whatever
``ModifyAllowedQueryArgumentsEvent`` adds. Every other key is stripped and the
visitor is redirected to the cleaned URL. An allowlist, because the grammar is
EXT:solr's to extend: a denylist would silently open every key a later
release adds. A redirect, because ignoring the parameters and rendering
normally would save nothing: every legacy URL of a page shares one page-cache
entry for the shell and runs a live query plus a render. A redirect runs
neither, and is a kinder answer than 403 for the bookmarks that already exist.

**POST: reduced, not authenticated.** A POST carrying ``tx_solr`` is what a
plain form without JavaScript sends, so it passes. Its body is reduced to the
keys a search form posts. A POST that also carries ``tx_solr`` in its query
string is refused, because Extbase would merge those arguments in past both
the reduction and the cache key.

Nothing proves that a POST came from a rendered form, and nothing could: a
script that fetches the page once has everything a browser has. Up to 1.0 the
forms carried an encrypted origin token for that purpose; it stopped no
request a single page fetch did not get around, and was removed
(:ref:`introduction-threat-model`). What limits a script is admission control
(:ref:`hardening-client-budget`).

.. _architecture-shape-guard:

4. The argument shape guard
---------------------------

EXT:solr's controller reads ``q`` and ``sort`` as strings, ``filter`` as a
list of strings and ``page``/``resultsPerPage`` as integers. An array where a
string belongs, such as ``tx_solr[q][]=x``, is a TypeError in the vendor and a
500 for the visitor. The keys are legitimate, so the legacy guard's allowlist
passes them; the shape is what is wrong.

This middleware runs on every page, guard on or off: a malformed value
crashes the vendor wherever it reads its arguments, on a page not yet rolled
out most of all. It runs after the guard, whose redirect is the cheaper
answer where it applies. The rules are ``SearchStateCanonicalizer::sanitize()``,
shared with the result cache, which refuses to store any state this
middleware would have changed. Malformed values are dropped, not refused, and
the response says so in ``X-Latch-Legacy-Arguments: malformed``.

.. _architecture-permalink-resolver:

5. The permalink resolver
-------------------------

A GET with ``latch_p`` renders the stored state as if the URL had carried it.
The state is written into the query parameters and the routing arguments,
because Extbase reads a plugin's GET arguments from the routing attribute,
not from ``getQueryParams()`` (``QueryArguments``).

It runs after the legacy guard, whose GET allowlist must not see the injected
arguments; before the free-text guard, so a stored query is still checked
against the vocabulary; and before the result cache, which keys a permalink
on its state. Redirects are described in :ref:`permalinks-broken-links`.

.. _architecture-free-text-guard:

6. The free-text guard
----------------------

In ``suggest`` mode only terms the index contains may search
(:ref:`configuration-free-text-mode`). The free text is consumed by the
vendor controller, so the only place to intervene is before it reads its
arguments. It applies to GET and POST alike, because Extbase merges the query
string into the plugin arguments.

A term is admitted in one of two ways. A **suggestion token** names a term
the suggest endpoint itself offered; ``q`` is then taken from the token, so a
mismatched pair cannot smuggle a different string past. Without a token,
**every word** must be an indexed term in the plugin's scope
(``FreeTextVocabulary``). A term over 100 characters or 8 words is dropped
before Solr is asked, since the check costs one query per word.

A term that passes neither check is dropped, not refused. The commonest cause
is a typo, and unfiltered results with a notice are a better answer than an
error. ``X-Latch-Free-Text: dropped`` and ``FreeTextTermRejectedEvent`` record
it.

.. _architecture-anchors:

The core anchors
----------------

``prepare-tsfe-rendering`` and ``csp-headers`` are marked ``@internal`` in
TYPO3 14.3, and there is no public anchor that guarantees
``frontend.typoscript``. ``MiddlewareStackTest`` turns a core change into a red
test rather than a silent reorder (:ref:`known-limitations-internal-middleware`).

.. _architecture-forms:

How a form is produced
======================

``Results.html`` calls ``latch:searchState(resultSet)`` once per section and
passes the result to every partial. The ViewHelper returns the form state:
plugin, page and language ids, ``q``, ``sort``, whether permalinks are on, a
dropped term, and the active filters in EXT:solr's flat ``facet:value`` form.
``SearchStateMemo`` holds one answer per result set for the render, keyed by
the result-set object in a ``WeakMap``, so two results plugins on one page
never share a state.

``Partials/Latch/State.html`` writes the plugin id (``latch_plugin``) and
hidden fields for every other facet's state; ``Latch/OptionList.html`` renders one ``<form
method="post">`` per facet inside the ``<details>`` shell of
``Latch/Facet.html``. Without JavaScript these forms are the interface. With
JavaScript the client rebuilds the same body from the live DOM, posts it with
``X-Latch-Action: search-html`` and swaps the ``data-latch-region`` elements of
the answer into the page.

The ViewHelper refuses to render under a renamed EXT:solr plugin namespace
(``PluginNamespaceException``): every middleware reads ``tx_solr``, and under
another name they would all see an empty state.

.. _architecture-plugin-id:

The plugin id
=============

A page can carry several results plugins, each with its own FlexForm: its own
filters, its own search scope. A form therefore says which plugin rendered it,
in the hidden field ``latch_plugin``. That is client input. EXT:solr loads the
FlexForm of whatever ``tt_content`` uid it is given, so an unchecked id would
let a request search with the scope of any plugin of the installation, hidden
ones included.

``PluginRecordFinder::verifiedOnPage()`` is the check: the id counts only when
it names a visible ``solr_pi_results`` element on the routed page or on its
default-language page. Everything that selects configuration or storage by
the id calls it first: the free-text guard (the vocabulary's scope), the
permalink endpoint (the scope stored with the link) and the result cache (the
key). An id that does not verify reads as 0, the page's TypoScript scope. The
render itself never uses the posted id: EXT:solr renders the plugins that are
on the page.

.. _architecture-token:

The suggestion token
====================

The one token left. In ``suggest`` free-text mode the suggest endpoint hands
out a token with every term it offers, and the free-text guard accepts the
term from it without asking Solr again (:ref:`architecture-free-text-guard`).

``TokenService`` issues and verifies it. The wire format is
``base64url(iv[16] + ciphertext + hmac[32])``, unpadded. The cipher is
AES-256-CBC with HMAC-SHA256 over iv and ciphertext, encrypt-then-MAC: the MAC
is verified before anything is decrypted. Keys are derived from
``SYS.encryptionKey`` with HKDF-SHA256 and the info strings
``solr_stateful_search/suggestion/{enc,hmac}/v2``. The info strings are
wire-format identifiers: changing one invalidates every token in flight, so
they are versioned, never renamed.

The claims are ``typ``, ``iat``, ``site``, ``page``, ``lang`` and ``term``
(``TokenClaims``). ``RequestBinding::isBoundTo()`` compares site and language
with the routed request; the page is not compared, because the suggester
answers on any page with a search box. A token lives 30 minutes
(``TokenService::TTL_SECONDS``); one issued more than 60 seconds in the future
is refused, which tolerates clock drift between web nodes.

.. _architecture-cache:

The result cache
================

Off by default (:ref:`configuration-result-cache-lifetime`). EXT:solr's
results plugin is a USER_INT and its arguments are cHash-excluded, so the page
cache only ever holds the page shell, and every search runs a Solr query and
the plugin's render. The result cache makes a state requested again within
the lifetime cost neither (:ref:`introduction-caching-argument`).

**What enters.** A resolved permalink GET, or a state POST without ``tx_solr``
in the query string whose ``latch_plugin`` names a results plugin on the
routed page (:ref:`architecture-plugin-id`). The second condition keeps the
cache to search pages: without it, a POST to any page of the site would store
that page once per made-up state. It also means a search rendered without a
content element, from TypoScript alone, is not cached.

**The key** (``ResultCacheKeyFactory``) is a sha256 over the :term:`canonical state`,
site, routed page, page type, language, the plugin, every other routed
argument of the page, the results-per-page EXT:solr keeps in the session, and
whatever ``ModifyResultCacheKeyEvent`` listeners add. The canonical state
(``SearchStateCanonicalizer``) groups, de-duplicates and sorts filters, so two
orders of the same filters share an entry. A body carrying fields outside the
protocol, ``tx_solr`` keys outside the allowlist, or malformed values is not
covered by the key and bypasses the cache.

**What may be cached** is ``ResultCachePolicy``'s decision. Not eligible: a
logged-in frontend or backend user, preview, a workspace, a session holding
anything besides the per-page value, a core cache instruction against
caching, or a ``ShouldCacheSearchResultEvent`` listener's veto. Not storable:
anything but a 200 with ``text/html``, a response carrying ``Set-Cookie``, a
render after which the cache instruction forbids caching, and a render that
used the CSP nonce.

**What is stored** (``CachedResponse``) is the body and every header except
the hop-by-hop ones, ``Set-Cookie``, CSP, ``Content-Length`` and
``Cache-Control``. A hit answers ``Cache-Control: private, no-store``: it
is the answer to a POST, and no shared cache may keep it. The cache sits inside ``csp-headers``, so a hit gets
fresh CSP headers.

**Growth.** Every distinct state is an entry, and a scraper walking novel
states creates one each. The cache does not bound that;
:ref:`hardening-cache-growth` describes what does.

.. _architecture-suggest-cache:

The suggest cache
=================

A second, smaller cache (``solr_stateful_search_suggest``) holds three kinds
of answers that do not depend on the visitor's search state: autocomplete term
lists, the free-text guard's exact-term checks, and the bounds of numeric range
facets. Without the last, every uncached render with a numeric range widget
would cost one Solr query more than vanilla EXT:solr.

The key (``SolrCacheKey``) covers the Solr core, the query, its filters and
parameters, and the stats field. The core matters because EXT:solr serves
each language from a core of its own and adds no language filter, so the same
query on two cores is two answers. The access filter carries the visitor's
groups, so a member's answers never reach anonymous visitors.

Term lists live for an hour. Bounds live for ten minutes, because bounds that
grow after a reindex would otherwise close an open range at a stale maximum.
Solr errors and missing bounds are never stored.

.. _architecture-permalinks:

Permalinks
==========

``PermalinkHandler`` mints, ``PermalinkResolverMiddleware`` resolves. Minting
keeps ``q``, the canonical filters and a
configured sort, checks size limits, and hashes site plus canonical state.
That hash is UNIQUE in the table, so concurrent mints of one state end in one
row.

The key (``PermalinkKey``) is the first six base36 characters derived from the
hash, so the same state always gets the same key, even after garbage
collection removed and a visitor re-minted it. A taken prefix extends the key
to 8, 10 or 12 characters. The URL text in front of the key
(``PermalinkTextBuilder``) is derived from the state on every build and never
stored, so a rule change migrates old links by one 301. See
:ref:`permalinks` for the configuration side.

.. _architecture-components:

Component map
=============

.. list-table::
   :header-rows: 1
   :widths: 25 75

   * - Namespace
     - Contents
   * - ``Cache``
     - Result cache key, policy, stored response, cache identifiers. The
       suggest cache's key is ``Search\SolrCacheKey``.
   * - ``Command``
     - Permalink garbage collection; the seam gate (``SeamGateCommand``,
       ``SeamProbe``), which checks that EXT:solr's facet values round-trip as
       filters against the live index.
   * - ``Configuration``
     - Typed readers for the extension configuration and the TypoScript
       settings.
   * - ``Endpoint``
     - The suggest and permalink answers, called by the action endpoint.
   * - ``Event``
     - The PSR-14 events (:ref:`events`).
   * - ``EventListener``
     - The client budget (:ref:`hardening-client-budget`).
   * - ``Exception``
     - ``SolrStatefulSearchException`` and its subclasses.
   * - ``Http``
     - ``Protocol`` (every wire name), the request reader
       ``SearchArguments``, the state writer ``QueryArguments``, JSON answers.
   * - ``Middleware``
     - The seven middlewares.
   * - ``Permalink``
     - Entity, repository, minter, key, URL and text builders.
   * - ``Search``
     - Everything that queries Solr: scoped queries, suggest terms, the
       free-text vocabulary, field stats, plugin configuration, and the check
       of a posted plugin id.
   * - ``Security``
     - The suggestion token (service, claims, request binding) and fetch
       metadata.
   * - ``State``
     - The ``tx_solr`` argument grammar: filter grouping and the canonical
       form.
   * - ``ViewHelpers``
     - The four ViewHelpers and the per-render memo.

.. _architecture-api:

What is API
===========

Three tiers, with three different promises.

**API, covered by semantic versioning.** A breaking change waits for a major
release and is announced in :ref:`upgrading`:

-  the PSR-14 events in ``Classes/Event`` and ``StripReason``;
-  the TypoScript settings and constants, and the extension configuration
   (:ref:`configuration`);
-  the CLI commands.

**Template contract, may change in a minor release.** Templates and the
client are shipped together and have to be able to change together. A site
that overrides partials depends on these names; every change to them is
listed in :ref:`upgrading` with what to adapt:

-  the four ViewHelpers, their arguments and return shape;
-  the partials ``Latch/Facet``, ``Latch/OptionList`` and ``Latch/State`` and
   their arguments;
-  the form field names, ``data-latch-*`` attributes and ``--latch-*`` custom
   properties (:ref:`reference`).

**Internal, may change in any release.** Everything else: every class marked
``@internal``, the exceptions, ``Http\Protocol`` as a PHP class, response
headers (they are diagnostics), cache identifiers, database tables and
middleware identifiers. They are listed in :ref:`reference` so they can be
found, not so they can be relied on.

Classes are ``final``; the few that are not are open only so that tests can
replace them, and say so.
