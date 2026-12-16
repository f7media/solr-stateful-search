.. include:: /Includes.rst.txt

.. _reference:

=========
Reference
=========

Every name this extension puts on the wire, into the markup, into the
database or onto the command line. All of them are covered by the
compatibility promise in :ref:`architecture-api`. Settings are described in
:ref:`configuration`, events in :ref:`events`, the partials in
:ref:`templates`.

.. _reference-fields:

Form fields and parameters
==========================

.. list-table::
   :header-rows: 1
   :widths: 30 70

   * - Name
     - Meaning
   * - ``tx_solr[q|filter|sort|page|resultsPerPage]``
     - EXT:solr's own search arguments, posted in the body of a :term:`state POST`.
       A GET keeps only ``q`` on pages where the legacy argument guard is on.
   * - ``latch_plugin``
     - The uid of the plugin instance that rendered the form. Hidden field of
       every state form. Client input: the server verifies it against the page
       before it selects that plugin's configuration.
   * - ``latch_suggestion``
     - A :term:`suggestion token` for the picked term, in ``suggest`` free-text mode.
   * - ``latch_action``
     - Body field. ``permalink`` asks for a permalink from a form posted
       without JavaScript; the answer is a redirect to it.
   * - ``latch_range_facet``, ``latch_range_from``, ``latch_range_to``
     - A range facet's name and bounds, from a form posted without
       JavaScript. Composed into one ``tx_solr[filter][]`` entry.
   * - ``latch_range_min``, ``latch_range_max``
     - The index bounds of that facet, used to close an open range.
   * - ``latch_range_kind``
     - ``date`` for a date range; absent for a numeric one.
   * - ``latch_p``
     - Query parameter or route-enhancer variable carrying a permalink slug,
       ``<text>-<key>`` or the key alone (:ref:`permalinks-url`).

.. _reference-headers:

HTTP headers
============

.. list-table::
   :header-rows: 1
   :widths: 30 25 45

   * - Header
     - Values
     - Meaning
   * - ``X-Latch-Action`` (request)
     - ``search-html``, ``suggest``, ``permalink``
     - Asks the search page URL for an endpoint action. Requires
       same-origin fetch metadata.
   * - ``X-Latch-Cache``
     - ``hit``, ``miss``, ``bypass``
     - Result cache outcome. ``bypass``: rendered and not stored (see
       :ref:`architecture-cache`). Absent: the request was not eligible.
   * - ``X-Latch-Legacy-Arguments``
     - ``stripped``, ``malformed``, ``refused``
     - The argument guards changed or refused the request.
   * - ``X-Latch-Free-Text``
     - ``dropped``
     - The free-text guard removed the term.
   * - ``X-Latch-Suggest``
     - ``retired``
     - EXT:solr's own suggest endpoint (typeNum 7384) answered with an empty
       list.
   * - ``X-Robots-Tag``
     - ``noindex, follow``
     - A result page opened with ``tx_solr[q]`` in the URL
       (:ref:`configuration-free-text-noindex`).
   * - ``Retry-After`` on a 429
     - seconds
     - The client budget refused the request
       (:ref:`hardening-client-budget`).

.. _reference-json:

JSON answers
============

All JSON answers carry ``Cache-Control: no-store``.

.. list-table::
   :header-rows: 1
   :widths: 25 75

   * - Action
     - Answer
   * - ``suggest``
     - ``{"suggestions": [{"term": "…", "token": "…"}]}``. ``token`` only in
       ``suggest`` free-text mode. Prefixes shorter than 2 or longer than 100
       characters get an empty list. At most 10 suggestions.
   * - ``permalink``
     - ``{"key": "k3x9qa", "url": "https://…"}``.
   * - any, on error
     - ``{"error": "<code>"}`` with one of the codes below.

.. list-table::
   :header-rows: 1
   :widths: 30 15 55

   * - Error code
     - Status
     - Cause
   * - ``unknown-action``
     - 400
     - ``X-Latch-Action`` names no action.
   * - ``not-a-search-page``
     - 404
     - The page has no computed TypoScript, so no results plugin.
   * - ``cross-origin``
     - 403
     - No same-origin fetch metadata.
   * - ``permalinks-disabled``
     - 404
     - ``settings.permalinks.enable`` is off.
   * - ``state-too-large``
     - 413
     - The state exceeds the permalink size limits
       (:ref:`permalinks-size-limits`).

A form posted without JavaScript gets the same status without a body.

.. _reference-data-attributes:

Data attributes
===============

The client binds to these attributes, never to classes. The first group is
what a site overriding the layout or templates must keep; the second is what a
site replacing one of the shipped partials must keep.

.. list-table::
   :header-rows: 1
   :widths: 30 70

   * - Attribute
     - Meaning
   * - ``data-latch-root="<plugin id>"``
     - Root of one plugin instance. The client looks for everything below
       inside it.
   * - ``data-latch-region="<name>"``
     - A block the client swaps after a background update. The shipped layout
       uses ``facets`` and ``results``; any name works.
   * - ``data-latch-announce``
     - The ``role="status"`` element whose text is announced after an
       update.
   * - ``data-latch-loading="<text>"``
     - On the root: the text announced while an update loads.
   * - ``data-latch-suggest``
     - A text input that becomes an autocomplete combobox.
   * - ``data-latch-autosubmit``
     - A control whose form is submitted on ``change``.

.. list-table::
   :header-rows: 1
   :widths: 30 70

   * - Attribute
     - Meaning
   * - ``data-latch-facet="<name>"``
     - A facet's form.
   * - ``data-latch-facet-type="<type>"``
     - Its type: ``options``, ``single``, ``toggle``, ``prefixGrouped``,
       ``hierarchy``, ``rootline``, ``rangeNumeric``, ``rangeDate``.
   * - ``data-latch-facet-panel="<name>"``
     - The facet's ``<details>``; its open state survives an update.
   * - ``data-latch-filter-box="<name>"``
     - The text box that filters a long option list.
   * - ``data-latch-search``
     - The search form and the did-you-mean form.
   * - ``data-latch-sorting``, ``data-latch-perpage``, ``data-latch-pagination``
     - The sorting, results-per-page and pagination forms.
   * - ``data-latch-remove="<facet:value>"``, ``data-latch-remove-all``
     - The forms that remove one active filter or all of them.
   * - ``data-latch-share``
     - The "link to this search" form.
   * - ``data-latch-share-result``, ``data-latch-share-url``
     - The hidden container and the read-only field the minted URL appears
       in.
   * - ``data-latch-share-copy``, ``data-latch-copied="<text>"``
     - The copy button, and the text it shows after copying.
   * - ``data-latch-live``
     - Created by the client: the polite live region it announces through.

The client sets ``data-latch-bound`` and ``data-latch-suggest-bound`` on
elements it has bound; they are not meant to be set in markup.

.. _reference-css:

CSS
===

Custom properties, set on ``:where(:root)`` so that any site rule overrides
them (:ref:`templates-look`): ``--latch-accent``, ``--latch-text``,
``--latch-muted``, ``--latch-surface``, ``--latch-border``, ``--latch-focus``,
``--latch-radius``, ``--latch-gap``, ``--latch-popup-shadow``,
``--latch-popup-z``, ``--latch-highlight``.

Classes carry the ``latch-`` prefix. The client adds ``latch-js`` to
``<html>`` once it runs. EXT:solr's Bootstrap 5 and ``tx-solr-*`` classes are
kept in the markup.

.. _reference-viewhelpers:

ViewHelpers
===========

Namespace ``latch``, mapped to ``F7Media\SolrStatefulSearch\ViewHelpers``.

.. list-table::
   :header-rows: 1
   :widths: 30 70

   * - ViewHelper
     - Returns
   * - ``latch:searchState(resultSet: resultSet)``
     - The form state: ``pluginId``, ``pageId``, ``languageId``,
       ``q``, ``sort``, ``permalinks``, ``droppedQ``, ``keepFilters`` and ``activeFilters``,
       each with ``facet``, ``facetLabel``, ``value``, ``flat`` and ``label``
       (:ref:`templates-state`). Resolved once per result set and render.
   * - ``latch:fieldStats(field: facet.field)``
     - ``{min, max}`` of a numeric Solr field, scoped like the search. Both
       0 when the field has no values.
   * - ``latch:pluginId()``
     - The default-language tt_content uid of the plugin being rendered, 0
       outside a plugin. For markup rendered before a result set exists.
   * - ``latch:assets()``
     - Registers the stylesheet and the script, both under the
       AssetCollector identifier ``solr-stateful-search``. Renders nothing.

The templates are added at ``templateRootPaths.30``, ``partialRootPaths.30``
and ``layoutRootPaths.30`` (:ref:`templates-rootpaths`).

.. _reference-runtime:

Runtime names
=============

.. list-table::
   :header-rows: 1
   :widths: 40 60

   * - Name
     - Meaning
   * - Admission actions
     - The ``$action`` of ``BeforeSearchRequestIsHandledEvent``:
       ``search-html``, ``suggest``, ``permalink``, ``search-get`` (a GET
       carrying ``tx_solr``), ``permalink-get`` (a permalink opened), or
       ``null`` for a state POST (:ref:`events`).
   * - Request attribute ``solr_stateful_search.droppedTerm``
     - The term the free-text guard dropped.
   * - Request attribute ``solr_stateful_search.permalink``
     - The resolved ``Permalink`` of a permalink request.
   * - sessionStorage keys ``latch:state:…``
     - The client's memory of a posted state, for the back button.
   * - Middleware identifiers ``f7media/solr-stateful-search/…``
     - ``action-endpoint``, ``range-argument-normalizer``,
       ``legacy-argument-guard``, ``argument-shape-guard``,
       ``permalink-resolver``, ``free-text-guard``, ``result-cache``
       (:ref:`architecture-lifecycle`).
   * - Event listener ``f7media/solr-stateful-search/client-budget``,
       rate limiter id ``solr-stateful-search-client-budget``
     - The client budget; the limiter id is the key for overrides in
       ``[SYS][rateLimiter]`` (:ref:`hardening-client-budget`).
   * - Caches ``solr_stateful_search_results``, ``solr_stateful_search_suggest``
     - Rendered responses (:ref:`hardening-cache-growth`); suggest term
       lists, exact-term checks and range bounds
       (:ref:`architecture-suggest-cache`).
   * - Table ``tx_solrstatefulsearch_permalink``
     - One row per shared state. Key column ``permalink_key``.

.. _reference-cli:

Console commands
================

``solr-stateful-search:permalink:gc [--days=180]``
   Deletes permalinks not opened within the given number of days
   (:ref:`permalinks-garbage-collection`).

``solr-stateful-search:seamgate --page=<uid> [--language=0] [--plugin=<uid>]``
   Checks that every facet value of a results plugin round-trips as a filter
   against the live index. Run it after every EXT:solr upgrade
   (:ref:`developer`).
