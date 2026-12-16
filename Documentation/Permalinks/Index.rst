.. include:: /Includes.rst.txt

.. _permalinks:

==========
Permalinks
==========

Closing the legacy URL grammar (:ref:`introduction-approach`) removes the
one thing a crawlable facet link doubled as: a shareable, bookmarkable URL
for a specific :term:`search state`. Permalinks restore that, deliberately and on
demand, without reopening the combinatorial link graph the rest of the
extension closes — a permalink is minted one at a time, by a form
submission, and is not a link any page renders.

The feature is opt-in
(:ref:`configuration-permalinks-enable`, ``settings.permalinks.enable``),
off by default, because every distinct shared state becomes a row in the
database for as long as nobody has cleaned it up.

.. _permalinks-what-is-stored:

What is stored
================

A permalink stores the *shareable* part of a search state: the query
(``q``), the active filters, and the sorting — canonicalised the same way
the result cache keys a state, so that two forms posting an equivalent state
in a different order produce the same permalink. **Page number and results
per page are deliberately not stored:** a shared search always starts at its
first page, in whoever opens it their own page-size setting, rather than
reproducing the sharer's pagination.

Each row is bound to the site, page and language of the request that minted
it, and to the plugin its form named when that plugin is on the page
(:ref:`architecture-plugin-id`), so a permalink only ever resolves on the
page it was minted for.

.. _permalinks-one-row-per-state:

One row per state
====================

The state's canonical form is hashed, and that hash is a ``UNIQUE``
database key: minting the same state twice — from two different visitors at
the same moment, or the same visitor twice — always yields the same row and
the same slug, rather than creating a duplicate. Concurrent minting is
handled by looking the state up first and inserting only when it is new; on
the rare race where two inserts overlap, the one that loses the database's
unique-constraint check re-reads the winner's row instead of failing.

.. _permalinks-size-limits:

Size limits
============

A script can post the permalink form as often as it likes and so, in
principle, mint an unbounded number of distinct permalink rows. The number of
mints is bounded by :term:`admission` control — ``BeforeSearchRequestIsHandledEvent``
fires with ``$action === 'permalink'`` just like any other endpoint action,
so the client budget or a site's own listener applies (:ref:`hardening`) — and the
*size* of each row is bounded outright:

- the query: at most 100 characters (the same bound the free-text guard
  itself enforces before ever asking Solr)
- filters: at most 50, each at most 200 characters
- sorting: at most 100 characters, and only ever a sort option the page's
  own EXT:solr configuration actually defines — a value that does not name a
  configured sort option is dropped from what gets stored rather than being
  passed through, since EXT:solr itself raises an error for an unknown sort
  field

A state that exceeds these bounds is refused with an HTTP 413 rather than
truncated silently.

.. _permalinks-url:

The permalink URL
====================

A permalink's URL is the search page's own URL with one further parameter,
``latch_p``, carrying the **slug**. A slug is a readable text followed by a
short key:

.. code-block:: text

   https://example.org/search?latch_p=typo3-blog-2025-k3x9qa&cHash=…
   https://example.org/search/s/typo3-blog-2025-k3x9qa          (with the route enhancer below)

The two parts have different jobs:

- The **key** (``k3x9qa``) identifies the state. It is derived from the
  state's hash — six lowercase base36 characters, extended to eight, ten or
  twelve when another state already holds that prefix — so the same state
  always gets the same key: minted twice, minted by two visitors at once, or
  minted again after the garbage collection removed it.
- The **text** (``typo3-blog-2025``) is decoration. It is derived from the
  stored state every time a URL is built and is never stored, so a later
  change to the text rules changes what a link looks like and nothing about
  what it resolves to. The text is the query term first, then the values of
  the active filters in canonical order (facets by name, values sorted
  within a facet); sorting never appears. The term takes part only when
  every word of it is in the index vocabulary (the same check the
  ``suggest`` free-text mode applies, here in both modes): a URL on the
  site's own domain is a publication, and what it publishes comes from the
  index, not from whoever minted the link. Each part goes through TYPO3's
  own slug rules (lowercase, transliterated, ``Größe`` becomes
  ``groesse``), a part that repeats an earlier one is dropped (the term
  ``TYPO3`` with the category ``TYPO3`` reads ``typo3``), and the whole is
  cut at 60 characters on a word boundary. A state with nothing readable —
  no admitted term, only range filters — gets the key alone.

Only facet values people can read take part: facets of type ``options``
(EXT:solr's default) and ``queryGroup``. Range facets carry values like
``202501010000-202512312359`` and hierarchy facets values like
``1-E/E201/``; both are skipped and stay in the state. A site can name the
facets itself with ``settings.permalinks.slug.facets``
(:ref:`configuration-permalinks-slug-facets`), which then replaces the type
rule — also the place to keep a facet out of URLs altogether, an author
facet for instance.

Two states can share a text (``Größe`` and ``Groesse`` as terms, or the
same term with an author filter that is not part of the text); the key
tells them apart, and that is fine. A link whose text does not match the
state — edited by hand, or built by an older version of the text rules —
is answered with one ``301`` to the canonical URL, so every state has
exactly one address; a bare key is redirected the same way.

Readable slugs publish the state in the URL, and so in referrers, server
logs and wherever the link is shared. Everything in them comes from the
index: facet values are public already, and a term appears only when the
vocabulary contains it, whatever the free-text mode. What the permalink
*searches* is a different matter — the stored state keeps the full term,
and in ``open`` mode the search runs with it even when the URL text does
not show it. ``settings.permalinks.slug = hash``
(:ref:`configuration-permalinks-slug`) hands out the key alone; links shared
in the other mode keep resolving and are redirected once to the bare form.
Links minted by a version before speaking slugs carry a random
12-character slug, which resolves unchanged and is never given a text.

.. _permalinks-route-enhancer:

A path instead of a query parameter
------------------------------------

As a query parameter, ``latch_p`` is deliberately **not** cHash-exempt, unlike
every ``tx_solr`` argument: TYPO3's own routing rejects a request whose
cHash does not match before this extension is even asked, so a guessed or
tampered slug never reaches the permalink resolver at all, and each valid
permalink is exactly one page-cache entry for the page shell (the results
plugin, being a ``USER_INT``, is still resolved separately — see
:ref:`introduction-caching-argument`).

A site that prefers ``/search/s/typo3-blog-2025-k3x9qa`` maps ``latch_p``
with a TYPO3 route enhancer; the permalink resolver reads the slug from the
routing arguments either way, so no code on this extension's side needs to
change. Marking the variable ``static`` is what drops the cHash from the
path — without it the enhancer still appends ``?cHash=…``. The key's
``UNIQUE`` column then plays the role the cHash played: an unknown key is
answered like any other broken link (below). For example:

.. code-block:: yaml

   routeEnhancers:
     SolrStatefulSearchPermalink:
       type: Simple
       limitToPages: [123]
       routePath: '/s/{permalink}'
       requirements:
         permalink: '[a-z0-9-]{6,80}'
       static:
         permalink: true
       _arguments:
         permalink: 'latch_p'

Replace ``123`` with the search page's own UID; ``routePath`` is appended to
the page's slug, so this example yields ``/search/s/…``. Adjust the segment
to taste, and if the site already has a broader enhancer that would match
the same path (a catch-all ``/s/{name}`` without ``limitToPages``, say),
put this one before it — enhancers are tried in configuration order. See
TYPO3's own routing documentation for the ``Simple`` enhancer's full set of
options.

.. _permalinks-broken-links:

Broken and old links
=======================

A slug whose key does not match the expected shape, is not found, was
minted for a different site, page or language, or whose stored payload
cannot be read back (a corrupted or truncated row) all resolve the same
way: a redirect to the plain, unfiltered search page. An old, mistyped or
garbage-collected permalink therefore degrades to a working search rather
than an error page. A slug whose key is found but whose text is not the
canonical one is not broken: it is redirected to the canonical URL.

.. _permalinks-garbage-collection:

Garbage collection
=====================

Every permalink is a database row for as long as it exists, whether or not
anyone still follows it. Remove the ones nobody opens any more with:

.. code-block:: bash

   vendor/bin/typo3 solr-stateful-search:permalink:gc --days=180

``--days`` (default ``180``) is the number of days since a permalink was
last accessed; a row untouched for longer is deleted. Set this up as a
recurring TYPO3 Scheduler task ("Execute console commands", pointed at
``solr-stateful-search:permalink:gc``) once permalinks are enabled on a
site — nothing removes stale rows on its own.
