.. include:: /Includes.rst.txt

.. _glossary:

========
Glossary
========

The words this manual and the code use, each for one thing only.

.. glossary::
   :sorted:

   admission
      The decision whether a search request may run at all, made by listeners on
      ``BeforeSearchRequestIsHandledEvent``: a rate limiter, a challenge, a
      firewall verdict. The extension ships one, the client budget, switched
      off (:ref:`hardening-client-budget`).

   canonical state
      A :term:`search state` with its filters grouped, de-duplicated and
      sorted, so that two orders of the same filters are one state. The
      result cache and permalinks key on it.

   cHash
      TYPO3's checksum over a URL's query parameters, which makes each
      parameter combination a page-cache entry of its own. EXT:solr excludes
      ``tx_solr[*]`` from it, so every facet combination shares one cache entry
      for the page shell and renders its results live.

   facet seam
      The point where EXT:solr's facet items meet its filter arguments: the
      value an item's ``getUriValue()`` returns must be accepted back as a
      filter. The forms of this extension depend on it; the :term:`seam gate`
      checks it.

   form state
      What ``latch:searchState`` returns for a template: the plugin id, the
      :term:`search state` and the labels the partials need.

   guard
      A middleware that filters request arguments: the legacy argument guard,
      the argument shape guard and the free-text guard.

   hit, miss, bypass
      The result cache's answer in ``X-Latch-Cache``: served from cache;
      rendered and stored; rendered and not storable.

   latch
      The prefix of this extension's wire names: ``latch_*`` fields,
      ``X-Latch-*`` headers, ``data-latch-*`` attributes, ``--latch-*``
      properties and the Fluid namespace. A latch holds a door in the position
      it was put in; here it holds a search state in place, so the state
      travels by form instead of by URL.

   legacy grammar
      The ``tx_solr[...]`` URL grammar of vanilla EXT:solr, where every facet
      combination is a crawlable GET. The legacy argument guard closes it.

   plugin id
      The ``tt_content`` uid of the results plugin that rendered a form,
      posted as ``latch_plugin``. Client input, verified against the page
      before it selects a plugin's configuration
      (:ref:`architecture-plugin-id`).

   rollout condition
      The TypoScript condition that enables rendering, and with it the guards,
      on chosen pages only (:ref:`configuration-rendering-pages`).

   search state
      The ``tx_solr`` arguments of one search: ``q``, ``filter``, ``sort``,
      ``page`` and ``resultsPerPage``.

   seam gate
      The console command ``solr-stateful-search:seamgate``, which checks the
      :term:`facet seam` against a live index.

   state POST
      A POST from one of this extension's forms, with or without JavaScript.
      It carries the :term:`plugin id`, a :term:`search state` or both.

   suggestion token
      The token the suggest endpoint mints for each term it offers in
      ``suggest`` free-text mode. Posted back, it admits exactly that term
      (:ref:`architecture-token`).

   USER_INT
      A TYPO3 content object rendered on every request, outside the page
      cache. EXT:solr's results plugin is one.
