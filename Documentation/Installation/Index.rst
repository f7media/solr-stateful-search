.. include:: /Includes.rst.txt

.. _installation:

============
Installation
============

.. _installation-requirements:

Requirements
============

- PHP 8.4 or 8.5
- TYPO3 14.3 LTS
- :composer:`apache-solr-for-typo3/solr` 14.0 or later, installed and
  configured with a working search on the site
- the ``mbstring`` and ``openssl`` PHP extensions (almost always present
  already; ``openssl`` is needed for the :term:`suggestion token`)
- EXT:solr's default plugin namespace, ``tx_solr``
  (``plugin.tx_solr.view.pluginNamespace`` left unchanged). The guard, the
  free-text guard, the result cache and permalinks read the search arguments
  under that name; a search page configured with another namespace refuses
  to render rather than run with all of them silently blind
  (:ref:`known-limitations-plugin-namespace`)

The extension targets TYPO3 14.3 and EXT:solr 14 only. It is not tested
against, and does not claim to work on, TYPO3 13 or EXT:solr 13.

.. _installation-require:

Require the package
====================

.. code-block:: bash

   composer require f7media/solr-stateful-search

This installs the extension and, transitively, EXT:solr if it is not already
required by the project (EXT:solr is a real Composer dependency, not merely
suggested).

If the extension did not previously exist in the project's vendor directory
— a fresh install rather than a version bump — run

.. code-block:: bash

   composer dump-autoload

once afterwards. TYPO3's Composer-mode package artifact is otherwise not
rebuilt, and the extension's ``Resources/Public/`` assets (its stylesheet and
JavaScript module) are not published into the public web directory until it
is.

.. _installation-activate:

Activate the Set
=================

The extension ships its configuration as a TYPO3 Set named
``f7media/solr-stateful-search``, which depends on EXT:solr's own Set
(``apache-solr-for-typo3/solr``). Add it to the site's
``config/sites/<site>/config.yaml``:

.. code-block:: yaml

   dependencies:
     - f7media/solr-stateful-search

Activating the Set on its own **changes nothing** on the frontend: both the
rendering override and the legacy-argument guard default to off
(:ref:`configuration`). This is deliberate, so that adding the dependency and
rolling out to specific pages are two separate, independently reversible
steps — see :ref:`configuration-rollout`.

.. _installation-database:

Database schema
================

The extension adds one table, for permalinks
(``tx_solrstatefulsearch_permalink``, see :ref:`permalinks`), and registers
two caches (``solr_stateful_search_results``, ``solr_stateful_search_suggest``)
that TYPO3's caching framework creates automatically. Run the schema update
after installing:

.. code-block:: bash

   vendor/bin/typo3 database:updateschema

or apply it through the *Database Analyzer* module in the TYPO3 backend
(*Admin Tools > Maintenance*).

The result cache needs the caching framework's garbage collection task:
with the default database backend nothing else removes expired entries, and
a crawler fills the table (:ref:`hardening-cache-growth`). Create the
scheduler task for ``solr_stateful_search_results`` as part of the
installation, not as an afterthought.

.. _installation-next-steps:

Next steps
==========

Continue with :ref:`configuration` to enable rendering on a page and to read
about every setting, and with :ref:`configuration-rollout` for a staged,
page-by-page rollout plan including the SEO implications.
