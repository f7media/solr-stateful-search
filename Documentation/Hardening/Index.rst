.. include:: /Includes.rst.txt

.. _hardening:

=========
Hardening
=========

This extension removes the crawlable facet link graph. It is not a
bot-detection service or a firewall, and a script that posts the rendered
forms is not stopped by it (:ref:`introduction-threat-model`). This chapter
is about the layers that deal with such a script: the budget this extension
ships, a rate limiter, a WAF — and about running the result cache safely.

.. _hardening-client-budget:

A budget per client address
===========================

Shipped, and off by default. Switched on, it allows each client address
``limit`` searches in ``interval`` seconds and answers ``429`` with
``Retry-After`` beyond that:

.. code-block:: typoscript

   plugin.tx_solrstatefulsearch.settings.clientBudget {
     enabled = 1
     limit = 60
     interval = 60
   }

These are TypoScript constants. The budget counts what costs a search: a
:term:`state POST`, an opened permalink, a ``tx_solr`` deep link, a permalink
being minted. It does not count ``suggest``, which fires once per keystroke.
It runs before the result cache, so a client over budget costs neither a Solr
query nor a cache row. The counter is the core's rate limiter (sliding
window, stored in the ``ratelimiter`` cache), the same one that limits
backend logins.

**Behind a proxy, configure** ``[SYS][reverseProxyIP]`` **first.** Until
then TYPO3 sees the proxy's address for every visitor, and one budget would
be shared by all of them. The budget protects against that mistake: while
the address it sees is private, loopback or reserved, it limits nothing and
writes a warning to the log for every request it would have counted. A
budget that seems to have no effect is usually this; read the log.

**What it bounds.** One address. Visitors behind one NAT share a budget, so
set the limit for an office, not for a person. A scraper that spreads its
requests over many addresses stays under every single budget; stopping it
takes signals across addresses, which is the job of :ref:`hardening-waf`.

Measured on the development instance with the budget's predecessor (a fixed
window of 60 requests per minute) at 10 never-seen states per second for
three minutes: one client address got 240 of 1 800 requests through and
Solr queries fell to 14 per 100 requests, while the same stream spread over
20 addresses stayed under each address's budget and passed in full.

A site that needs another policy — per action, per user group, a challenge
instead of a refusal — leaves the budget off and listens to
:ref:`events-before-search-request-is-handled` itself.

.. _hardening-rate-limiting:

Rate limiting: b13/rate-limiting
===================================

`b13/rate-limiting <https://github.com/b13/rate-limiting>`__ is a TYPO3
frontend middleware built on the Symfony rate-limiting component, configured
per site through Site Sets. It can limit requests by URL pattern, HTTP
method, User-Agent pattern and IP (with configurable IP-block masking), and
logs blocked requests to the database. Consult its own documentation for the
authoritative, current list of settings; do not assume the example below is
complete.

One detail matters specifically for this extension: b13/rate-limiting's
``urlPatterns`` setting matches against the request URL, and its own
documented example for faceted search matches the string ``tx_solr`` in the
URL — which is exactly what this extension removes from state-changing
requests. A policy meant to limit search interactions on a page this
extension renders should match on the **page's own path plus the POST
method**, not on a ``tx_solr`` URL pattern, or it will silently not apply to
anything this extension does:

.. code-block:: yaml

   settings:
     rateLimiting:
       enabled: true
       limit: 50
       interval: '1 minute'
       methods:
         - GET
         - POST
       urlPatterns:
         - '/search'

``GET`` is in the list on purpose: a ``?tx_solr[q]=`` deep link and a
permalink are GETs that cost a Solr query each.

Because rate limiting like this runs as its own middleware, independently
of this extension, it applies uniformly to every request against the matched
path — it cannot by itself distinguish a search, a suggest request, a
permalink mint and an ordinary page view. Where that distinction matters, use
the shipped budget (:ref:`hardening-client-budget`) or a listener of your own
on :ref:`events-before-search-request-is-handled`: the event fires with the
specific ``$action`` before this extension does anything else, including
consulting the result cache.

.. _hardening-cache-growth:

Bounding the result cache
============================

This section applies once the result cache is switched on; it is off by
default. The result cache stores one compressed, rendered page per distinct
search state. Its lifetime (:ref:`configuration-result-cache-lifetime`) bounds how
long an entry is *served*, not how long it is *stored*: the default
database backend deletes nothing on the request path, it only skips expired
rows. Against a visitor who repeats states the cache saves Solr queries;
against a crawler that walks distinct states it saves nothing and adds one
row per request — measured in review at about 2 000 rows in 22 seconds from
a single client, with a 0 % hit rate. A state that matches nothing is stored
like any other, so invented filter values cost a row as well. Three layers
bound that, and the first is a precondition for switching the cache on:

#. **Run the caching framework's garbage collection.** Create a scheduler
   task of type *Caching framework garbage collection* for the cache
   ``solr_stateful_search_results`` and run it every 15 minutes. Without it
   the table grows until the next page-cache flush (the cache is in the
   ``pages`` group, so an editor's flush empties it too). A run removes
   the rows whose lifetime is over and keeps the rest, so the table holds
   up to about *rate × (lifetime + GC interval)* rows: at 10 new states per
   second, a lifetime of 5 minutes and a 15-minute schedule,
   about 12 000 rows or 38 MB at about 3 KB per row. Measured on the
   development instance, a run after the lifetime removed all 1 801
   expired rows and kept the 601 written in the minute before it.
#. **Prefer a bounded backend.** A Redis backend with ``maxmemory`` and an
   ``allkeys-lru`` eviction policy caps the cache at a fixed size whatever
   the traffic does; a crawler then evicts its own entries first. Configure
   it in ``config/system/additional.php`` by overriding
   ``$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['solr_stateful_search_results']``
   before this extension's default applies (the default is set only when no
   configuration exists).
#. **Budget new states per client**
   (:ref:`hardening-client-budget`). A client over budget writes no row.

Measured on the development instance at 10 never-seen states per second for
three minutes, without a budget: every request cost one Solr query and left
one row of about 3 KB (5.6 MB in all) until garbage collection removed it
after the lifetime.

.. _hardening-waf:

WAF and edge
==============

A Web Application Firewall or an edge/CDN layer (Cloudflare, Fastly and
similar) is complementary, not optional, for a site under active scraping:
it can act on signals — IP reputation, request rate across the whole site
rather than one page, TLS fingerprints, challenge/CAPTCHA — that neither
this extension nor a per-site rate limiter has access to. Nothing in this
extension assumes or requires a particular WAF; the :term:`admission`-control event
(:ref:`events-before-search-request-is-handled`) is the integration point if
a WAF's verdict needs to be checked again, in-application, before a search
request runs.

.. _hardening-what-it-does-not-do:

What this extension does not do
==================================

To state it plainly, once more, in one place:

- It does not detect bots or score requests.
- It does not limit anything unless the client budget is switched on, and
  then only per address.
- It does not authenticate or authorize visitors, and it cannot tell a form
  a visitor submitted from one a script posted
  (:ref:`introduction-threat-model`).
- It does not protect content a visitor is not otherwise authorized to see —
  access control for restricted documents is EXT:solr's and the site's own
  concern, unchanged by installing this extension.

.. _hardening-csp:

Content Security Policy
==========================

The client module (:ref:`templates-client`) is written to be CSP-clean: it
contains no inline scripts or inline event handlers, never assigns to
``innerHTML``/``outerHTML``, and never calls ``eval`` or an equivalent. It
needs no ``'unsafe-inline'`` or per-page script hash to run.

Two things follow from how the result cache interacts with CSP that are
worth knowing when tightening a policy:

- A cached response is served **without re-running the render**, and TYPO3's
  CSP nonce/hash collection happens during rendering. A response that was
  produced using the CSP nonce is therefore never cached in the first place
  (the result cache middleware sits inside ``csp-headers`` and skips any
  render that used a nonce) — otherwise a cache hit would replay stale CSP
  headers, or none at all, alongside HTML that assumed the original
  request's headers.
- A cache hit still passes back out through TYPO3's own CSP header
  middleware, so it always gets a fresh, request-appropriate ``Content-Security-Policy``
  header. The stored entry carries the HTML body and the headers the render
  set — ``config.additionalHeaders``, ``Content-Language``, ``Link`` and so
  on — so a hit answers with the same header set as a miss; what it never
  stores is the CSP header itself (the core skips its own when one is
  present), ``Content-Length``, ``Set-Cookie``, ``Cache-Control`` (a hit is
  always ``private, no-store``) and the hop-by-hop
  headers.

.. _hardening-whole-page-cache:

The whole-page result cache and other page content
======================================================

The result cache (:ref:`configuration-result-cache-lifetime`) stores a
complete rendered response for a search page, keyed on the canonical search
state. Because the response is the *whole* page, not only the search
results region, **any other ``USER_INT`` content on the same page — a
different plugin, a personalised block, anything that is not itself part of
the search — is frozen at whatever it rendered at cache-write time, for the
cache's lifetime.** This is a direct consequence of caching full-page
responses (:ref:`introduction-approach`) rather than only the plugin's own
markup fragment.

Three things bound the practical impact:

- **Session data bypasses the cache outright.** A request whose frontend
  session carries anything beyond EXT:solr's own results-per-page value (the
  one thing the cache key already accounts for) is never served from or
  written to the result cache — a visitor's cart, wizard progress, or
  EXT:solr's own "last searches" list is never at risk of leaking into
  another visitor's cached page.
- **A body with fields outside the extension's own bypasses the cache
  outright.** A :term:`state POST` that carries any top-level field other than
  ``tx_solr`` and the extension's ``latch_*`` fields — another plugin's form
  input on the same page, say — is never served from or written to the
  result cache, because that field may change what the page renders without
  changing the cache key. A site that adds its own fields to the search forms
  therefore gives up caching for the requests that carry them.
- The cache lifetime (:ref:`configuration-result-cache-lifetime`) is
  typically minutes, not hours, so any frozen content unfreezes on its own
  shortly.

If a page renders something that must always be current regardless of the
search cache — a stock counter, a live announcement banner — a site has two
event-based ways to opt it out, without disabling the result cache for
everything else on the page:

- listen for :ref:`events-should-cache-search-result` and call
  ``disableCaching()`` when the request should never be served from or
  written to the cache at all; or
- listen for :ref:`events-modify-result-cache-key` and add a part
  (``addPart()``) for whatever varies the content in question, so that
  distinct values get distinct cache entries instead of sharing one.
