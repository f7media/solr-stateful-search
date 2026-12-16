.. include:: /Includes.rst.txt

.. _upgrading:

=========
Upgrading
=========

This is the extension's first public release; there is no earlier published
version to upgrade from; and it is safe to skip this page for a first
installation (start at :ref:`installation` instead).

From a future release onward, this page and the repository's root
``UPGRADING.md`` file will record every change that needs action when moving
between versions — a changed default, a renamed setting, a database
migration, a changed wire format (:ref:`events`, the ``data-latch-*``
attributes) that a site's own customisations rely on. The full history of
additions, changes and fixes for every released version is kept in the
repository's ``CHANGELOG.md``, following the `Keep a Changelog
<https://keepachangelog.com/>`__ convention.

If a project previously carried an in-house, project-specific copy of a
similar stateful-search implementation and is migrating to this published
extension, that migration is out of scope for this manual: the wire format
(``Http\Protocol`` — field names, the action header, the permalink
parameter), the database schema, and the TypoScript namespace
(``plugin.tx_solrstatefulsearch``) are all specific to this extension and
were not designed to be compatible with any predecessor.
