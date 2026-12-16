.. include:: /Includes.rst.txt

.. _troubleshooting:

===============
Troubleshooting
===============

Most of what the extension does to a request is visible in a response
header. Open the browser's network panel, find the search request, and read
its ``X-Latch-*`` headers first (:ref:`reference-headers`).

.. _troubleshooting-stripped:

Filters in a link disappear
===========================

**Header:** ``X-Latch-Legacy-Arguments: stripped`` on a redirect.

The link used the :term:`legacy grammar`, ``tx_solr[filter][]=…`` in the URL.
On pages where the legacy argument guard is on, a GET keeps only ``q``. This
is intended. To share a filtered search, use a permalink (:ref:`permalinks`).
A site that needs one more deep-linkable argument adds it with
``ModifyAllowedQueryArgumentsEvent``.

.. _troubleshooting-403:

A form answers 403
==================

**Header:** ``X-Latch-Legacy-Arguments: refused``.

The POST carried ``tx_solr`` in the query string of its action URL as well as
in its body; a form's ``action`` must be the plain page URL. A 403 without
that header is the fetch-metadata check: the browser said the POST came from
another site.

.. _troubleshooting-not-cached:

Searches are never served from cache
====================================

**Header:** ``X-Latch-Cache`` missing, or ``bypass``.

The result cache is off unless ``resultCacheLifetime`` is set
(:ref:`configuration-result-cache-lifetime`); then no response carries the
header. With the cache on:

``bypass`` means the request was rendered but could not be stored: not a 200
with HTML, a ``Set-Cookie`` header, a content element that disabled caching,
use of the CSP nonce, or form fields the cache key does not cover. A missing
header means the request was not eligible: a logged-in frontend or backend
user, preview or workspace, session data besides the results-per-page value,
a ``ShouldCacheSearchResultEvent`` listener, or a form whose ``latch_plugin``
does not name a results plugin on the page (a search rendered without a
content element, a template that dropped the field). A session started by another
extension on the search page is the most common cause
(:ref:`architecture-cache`).

.. _troubleshooting-dropped:

The search term is ignored
==========================

**Header:** ``X-Latch-Free-Text: dropped``.

``settings.freeText.mode`` is ``suggest``, and the term was neither picked
from the suggestions nor found word by word in the index. The page shows a
notice with the dropped term. An unknown mode value also behaves like
``suggest`` and logs a warning (:ref:`configuration-free-text-mode`).

.. _troubleshooting-suggest:

Autocomplete shows nothing
==========================

**Header:** ``X-Latch-Suggest: retired`` on a GET with ``type=7384``.

That is EXT:solr's own suggest endpoint, which the Set retires; a script of
the site still calls it. Inputs marked ``data-latch-suggest`` use this
extension's endpoint instead. To keep the old endpoint during a migration,
see :ref:`configuration-suggest-keep-legacy-endpoint`. The new endpoint
answers nothing for prefixes shorter than 2 characters, and 403
``cross-origin`` when the request is not same-origin.

.. _troubleshooting-permalink:

A permalink opens the plain search page
=======================================

The key is unknown, or the row was minted for another site, page or
language. Rows not opened within the garbage collection's window are deleted
(:ref:`permalinks-garbage-collection`). See :ref:`permalinks-broken-links`.

.. _troubleshooting-404:

An action answers 404 ``not-a-search-page``
===========================================

The page was served from the page cache without a USER_INT, so it has no
computed TypoScript and no results plugin. The client posted to the wrong
page; its forms post to their own ``action`` URL, so check the ``action`` of
a search box rendered on a content page.

.. _troubleshooting-namespace:

The search page fails with exception 1790300102
===============================================

``plugin.tx_solr.view.pluginNamespace`` was changed. Every part of this
extension reads ``tx_solr``, so the page refuses to render rather than run
unprotected. Keep the default namespace
(:ref:`known-limitations-plugin-namespace`).

.. _troubleshooting-seam-gate:

The seam gate fails after an EXT:solr upgrade
=============================================

A facet type's ``getUriValue()`` no longer produces a value EXT:solr accepts
back as a filter, so the forms of that facet type stop filtering. Report the
facet type and the ``posted value`` and ``observed`` columns of the command's
output to this extension's issue tracker before rolling the upgrade out.
