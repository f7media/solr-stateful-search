.. include:: /Includes.rst.txt

.. _developer:

=========
Developer
=========

This page is for anyone working on the extension itself, rather than on a
site that consumes it — contributing a fix, extending it, or verifying a
change against EXT:solr's own behaviour. How the code is organised, and which
parts are a promise to sites, is in :ref:`architecture`.

.. _developer-dev-instance:

The dev instance
==================

The repository carries its own throwaway TYPO3 14 + EXT:solr 14 instance
for development, installed under ``.Build/`` (git-ignored) via the
repository's own ``composer.json`` (``require-dev``). It runs under ddev as
project **``latch``**, with a Solr service built from EXT:solr's own Docker
image.

.. code-block:: bash

   Build/setup.sh

brings the instance up (``ddev start``, ``ddev composer install``, a first
TYPO3 setup if needed), imports the fixture content and indexes it into
Solr. It is idempotent — safe to re-run after pulling changes.

The fixture content comes from a dev-only extension, ``latch_fixture``
(``Build/fixture/latch_fixture``, a Composer path repository, never shipped
with the package), which imports the Project Gutenberg public-domain
catalogue as realistic, multi-facet data: options, multi-value options,
hierarchy, date range, numeric range and prefix-grouped facets are all
exercised against real records rather than synthetic test fixtures, and a
second site sharing the same Solr core plus a group of access-restricted
records back the scoping tests (:ref:`developer-gate`, the ``functional``
check). Set ``LATCH_LIMIT`` to cap the import for a quicker local run:

.. code-block:: bash

   LATCH_LIMIT=2000 Build/setup.sh

.. _developer-gate:

The gate
=========

.. code-block:: bash

   Build/gate.sh              # every check
   Build/gate.sh unit phpstan # selected checks
   Build/gate.sh --list       # list the available checks

runs the same checks CI runs, through ``ddev exec`` locally and directly
when ``CI`` is set. It fails fast on the first failing check and prints
enough output to diagnose it. The checks, roughly in the order they run:

``composer``
   ``composer validate --strict`` and ``composer install``.
``phpstan``
   Static analysis at PHPStan level 8, using ``saschaegerer/phpstan-typo3``.
``cs``
   Coding-standard check (``php-cs-fixer check --diff``).
``unit``
   The PHPUnit unit test suite.
``functional``
   The PHPUnit functional suite, against the Solr service — includes the
   scoping tests (fe-group-restricted and second-site documents excluded
   from suggest, stats and search).
``scrub``
   Greps the whole tree for leftover project- or customer-specific names and
   identifiers; must return nothing.
``client``
   Lints and builds the JavaScript/CSS client from ``Build/src``, checks the
   built size budget, and fails if the committed ``Resources/Public`` files
   differ from what the sources build to.
``package``
   Builds the TER artefact with ``tailor`` and checks its contents.
``fixture``, ``render``, ``seamgate``, ``html``, ``a11y``, ``smoke``
   Dev-instance-only checks (skipped in CI): fixture import, a live render
   smoke test, the seam-gate command
   (:ref:`developer-seamgate`), HTML validity (the Nu Html Checker),
   accessibility (axe-core) and a Playwright-style browser smoke test of the
   client. Reports land in ``Build/reports/``.

.. _developer-tests:

Running tests directly
========================

.. code-block:: bash

   ddev exec .Build/bin/phpunit -c Build/phpunit/UnitTests.xml
   ddev exec typo3DatabaseDriver=pdo_sqlite .Build/bin/phpunit -c Build/phpunit/FunctionalTests.xml

The functional suite needs the Solr service (``ddev`` starts it as part of
the project) and runs against an in-memory SQLite database by default via
``typo3DatabaseDriver=pdo_sqlite``.

.. _developer-client-build:

Building the client
======================

The shipped JavaScript module and stylesheet
(:ref:`templates-client`) are built from ``Build/src/js`` and
``Build/src/css`` with esbuild:

.. code-block:: bash

   cd Build
   npm ci
   npm run build

The build is deterministic (no timestamps, source maps or "legal comments"
embedded), so the gate's ``client`` check can assert that a committed
``Resources/Public`` is exactly what the current sources produce — run the
build and commit the result after changing anything under ``Build/src``.

.. _developer-seamgate:

The seam-gate command
========================

.. code-block:: bash

   vendor/bin/typo3 solr-stateful-search:seamgate --page <uid>

Proves, against a live index, that every facet value the rendered markup
posts back actually round-trips as a filter for the installed EXT:solr
version — not something to assume, since ``getUriValue()`` is implemented
differently per facet family and is exactly the kind of thing an EXT:solr
release can change underneath this extension. It runs in-process (the same
``SearchResultSetService`` the vendor controller itself uses, built from the
target page's own TypoScript and FlexForm configuration), so it needs no
running web server or HTTP client, only a reachable Solr core.

Re-run it after upgrading EXT:solr, against a page carrying a
``solr_pi_results`` plugin instance with a representative facet
configuration.

.. toctree::
   :hidden:

   Architecture
