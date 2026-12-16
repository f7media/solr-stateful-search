.. include:: /Includes.rst.txt

.. _start:

=====================
Solr Stateful Search
=====================

:Extension key:
   solr_stateful_search

:Package name:
   f7media/solr-stateful-search

:Language:
   en

:Author:
   F7 Media GmbH

:License:
   This extension is published under the GPL-2.0-or-later license.

Stateful, POST-based faceted search for :composer:`apache-solr-for-typo3/solr`
(EXT:solr) on TYPO3. It replaces facet links with POST forms, so a crawler finds no link to
follow, and closes the legacy ``tx_solr`` URL grammar on the pages it
renders. Permalinks, a result cache and a budget per client address are
opt-in. Start with :ref:`introduction-fit`.

This manual is for TYPO3 integrators and site operators. It assumes you
already run EXT:solr and know how to configure a TYPO3 site; it does not
explain EXT:solr itself.

.. toctree::
   :maxdepth: 2
   :titlesonly:

   Introduction/Index
   Installation/Index
   Configuration/Index
   Templates/Index
   Events/Index
   Reference/Index
   Permalinks/Index
   Hardening/Index
   Upgrading/Index
   KnownLimitations/Index
   Troubleshooting/Index
   Glossary/Index
   Developer/Index
