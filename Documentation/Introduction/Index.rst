.. include:: /Includes.rst.txt

.. _introduction:

============
Introduction
============

.. _introduction-problem:

The problem
============

EXT:solr's faceted search renders every facet combination as a plain
``<a href>`` link, for example
``?tx_solr[filter][0]=type:ebook&tx_solr[filter][1]=language:en``. Two
properties of that URL turn it into a load problem rather than a mere
readability one:

#. Every ``tx_solr[*]`` request argument is excluded from TYPO3's cHash
   calculation, so it never varies which page-cache entry a request maps to.
#. EXT:solr's ``results`` plugin is rendered as a ``USER_INT`` — a content
   object TYPO3 re-executes on every request, even when the surrounding page
   is otherwise served from cache.

Put together: the page cache holds only the page *shell*. Every distinct
combination of filters, sorting and paging — and a search page with even a
handful of facets has combinatorially many of them — runs a live Solr query
and a full Fluid render, on every single request, because there is no cache
entry a repeat request could ever hit. A search page is, structurally, a
cache-proof endpoint with an effectively unbounded number of URLs pointing at
it.

That was a tolerable cost while traffic was dominated by human visitors
clicking a handful of facets. It stopped being tolerable once crawlers
started following those links mechanically. Link-following bots of many
kinds — search engine crawlers doing their job, and since 2024/2025 a
growing wave of AI training and agent crawlers that are considerably less
polite about it — walk exactly this kind of combinatorial link graph, each
click a fresh, uncached Solr query and render. Several public reports from
2024 through 2026 describe the same pattern independently: bandwidth and CPU
exhaustion traced back to faceted search or filter URLs, on TYPO3/Solr sites
as well as on other platforms such as Drupal. The pattern recurs because the
underlying mechanism — cHash-exempt filter arguments plus a ``USER_INT``
result plugin — is a property of how EXT:solr renders facets, not of any one
site's configuration.

.. _introduction-fit:

Does this extension fit?
========================

Ask this first, because the cheaper answer is often the right one:

**Would robots.txt, ``nofollow`` and one rule at the edge be enough?** A
``Disallow`` for ``*tx_solr*`` and ``rel="nofollow"`` on facet links keep
polite crawlers out. A rule at the edge — a CDN, a WAF or a reverse proxy in
front of the web server — that challenges or limits requests carrying
``tx_solr[filter]`` handles the impolite ones without touching a template.
A site that controls such a layer should start there.

This extension is for the sites where that is not enough or not available:

- **It fits** when nobody on the project can configure an edge layer (shared
  or managed hosting, a data centre run by another department), when
  crawlers ignore robots.txt and the web server is all there is, and when
  the site's findability does not depend on indexed filter combinations.
- **It does not fit** when an edge rule already solves the problem, when the
  site's SEO is built on indexed facet landing pages
  (:ref:`configuration-rollout-seo`), or when the project's own EXT:solr
  templates are heavily customised: this extension replaces the result
  templates and partials, and every customisation has to be carried over
  (:ref:`templates`).

What it changes for a visitor is listed under :ref:`known-limitations`: the
address bar no longer shows the filter state, and sharing a state goes
through a permalink.

.. _introduction-approach:

The approach
============

This extension does not try to detect the resulting traffic. It removes the
thing being walked:

Facets become POST forms
   Every facet option, the sorting control, pagination and the per-page
   selector are rendered as ``<form method="post">`` instead of a link. A
   crawler that follows ``<a href>`` links and never submits a form finds
   nothing to enumerate.

A closed legacy URL grammar
   Overriding the templates removes the *link graph*. It does not, by
   itself, remove the *URL grammar*: EXT:solr's own ``SearchController`` is
   left untouched and still reads ``tx_solr[filter]``, ``tx_solr[page]`` and
   so on from the request. On a page this extension renders, the legacy
   argument guard (:ref:`configuration-legacy-arguments`) closes that
   grammar for GET: a request carrying anything beyond an allow-listed
   free-text query is redirected to the clean URL before the page renders.
   Old links from an index or a sitemap therefore cost a redirect, not a
   search.

Opt-in permalinks
   A page without crawlable facet links also has no shareable URL for a
   given :term:`search state`. Permalinks (:ref:`permalinks`) close that
   gap deliberately: a visitor can mint a stable URL for one specific state
   on demand, without reopening the combinatorial link graph.

Opt-in: a result cache and a budget per client address
   Two further pieces are shipped switched off. The result cache
   (:ref:`introduction-caching-argument`) reuses the rendered page of a
   repeated state. The client budget (:ref:`hardening-client-budget`)
   answers ``429`` to an address that asks for more searches per minute
   than a site allows. Neither is needed for the effect above.

.. _introduction-threat-model:

Threat model
============

Be precise about what this extension defends against, because it is easy to
over-claim. There are three classes of adversary to consider:

Link-following crawlers
   Bots — well-behaved and otherwise — that discover URLs by following
   ``<a href>`` elements and do not submit forms. **They find no link to
   follow**: with facets rendered as POST forms, the combinatorial URL space
   does not exist as discoverable links any more. This is a statement about
   the mechanism. How large the effect is on a given site depends on its
   traffic; measure it in the access log before and after the rollout.

Blind enumerators of legacy URLs
   Requests that construct ``tx_solr[filter][]=...`` query strings directly
   — from an old sitemap, a cached index, or a script that never looked at
   the current page. **Redirected by the legacy argument guard** to the
   clean page (:ref:`configuration-legacy-arguments`), before any search
   runs.

Scripts that post the forms
   A script, or a browser under automation, that posts the forms as a
   visitor's browser would. **Not stopped.** A state POST needs nothing a
   script cannot send. Measured against a stream of never-seen filter
   combinations, the extension costs what vanilla EXT:solr costs: one Solr
   query and one render per request (:ref:`hardening`). The client budget
   bounds one address; a scraper spread over many addresses is the job of a
   WAF or an edge layer.

One request stays open by design: a GET with a free-text query,
``?tx_solr[q]=…``, is the one deep link the guard keeps, and in the default
free-text mode it runs a search for any term
(:ref:`configuration-free-text-mode`). Its result pages carry ``noindex``.

None of this is access control. A site with access-restricted search
results needs its own authorization layer, with or without this extension.

.. _introduction-caching-argument:

What the result cache does, and what it does not
=================================================

EXT:solr's result plugin is rendered uncached for every request, GET or
POST (:ref:`introduction-problem`). Switching the transport to POST does
not make that operation more expensive, and it does not make it cheaper
either: it removes the link graph, which is a different effect.

The result cache is what makes a *repeated* state cheaper. It stores the
complete rendered response keyed on the canonicalised search state — query,
filters, sort, page, per-page, language, site, routed page and plugin — and
serves a repeat of that state without Solr and without Fluid, for a bounded
lifetime. It serves GET permalinks the same way.

What that is worth, measured on the development instance
(``Build/bench/results.md``):

- A hit answers in roughly half the time of a render. TYPO3 still boots for
  every request; the cache saves the search and the templating, not the
  request.
- In those runs the render, not Solr, was the cost: Solr stayed under 7 % of
  one core while the web container used a full core. The cache therefore
  relieves the web server first and the search server second.
- Against states nobody asked for before, the hit rate is 0 %. The cache
  then saves nothing and adds one stored row per request.

It is off by default for that last reason, and because the default database
backend needs a garbage collection task before it is safe to run
(:ref:`hardening-cache-growth`). Turn it on for a search whose visitors
repeat states — a few popular filters, a paged result list — and leave it
off otherwise.

.. _introduction-what-it-is-not:

What this is not
=================

This extension complements a Web Application Firewall and a rate limiter
(see :ref:`hardening`); it does not replace either. It does not detect bots,
score requests, or judge who is requesting a search. It changes the *shape*
of the thing being requested — from a crawlable link graph to a set of form
posts — so that the layers whose job is admission control have something
identifiable to act on.

.. _introduction-name:

About the name
==============

"Stateful" names what changed compared with vanilla EXT:solr: the
:term:`search state` no longer lives in a crawlable URL. It travels in the
body of a form POST, and the server keeps what follows from it: on request a permalink, and with the
result cache switched on the rendered result. It does not mean a
server-side session: the extension stores nothing per visitor, and a request
carries its whole search state with it.
