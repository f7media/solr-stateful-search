.. include:: /Includes.rst.txt

.. _templates:

===========================
Templates and customisation
===========================

.. _templates-rootpaths:

Fluid root paths
==================

The extension overrides EXT:solr's rendering by registering its own Fluid
root paths at index 30:

.. code-block:: typoscript

   plugin.tx_solr.view {
     templateRootPaths.30 = EXT:solr_stateful_search/Resources/Private/Templates/
     partialRootPaths.30 = EXT:solr_stateful_search/Resources/Private/Partials/
     layoutRootPaths.30 = EXT:solr_stateful_search/Resources/Private/Layouts/
   }

TYPO3's root path resolution is highest-index-first, so on a page where this
Set is active the effective order is:

#. index 0 — EXT:solr's own, vanilla templates
#. index 10 — whatever ``plugin.tx_solr.view.*RootPath`` constants a site or
   another Set defines
#. **index 30 — this extension**
#. above 30 — a site's own overrides

A site that wants to further customise the rendering — its own result-type
partials, its own layout, a facet's label — adds a root path at an index
above 30 and overrides only the specific template or partial it needs to
change; anything it does not override falls through to this extension's
version at index 30, not to EXT:solr's vanilla one. A site that already
reskins EXT:solr between index 10 and 30 (a common pattern in existing
projects) should check each partial it overrides there against this
extension's own version once the Set is activated, because ours takes
precedence.

.. important::

   Every partial this extension does not override for a given facet or
   result type falls through to EXT:solr's own, which renders the vendor
   ``<a href>`` links this extension exists to remove. In practice this
   extension ships a counterpart for every vendor template, partial and
   layout used by the ``results`` plugin, precisely so that this fall-through
   case does not occur. If you set an EXT:solr ``partialName`` option (for
   example to switch a facet's rendering) to a partial name this extension
   does not itself provide, you reopen the crawlable link graph for that one
   facet. When in doubt, copy this extension's own partial as the starting
   point for a customisation rather than pointing at a vendor one.

.. _templates-building-blocks:

Building blocks
=================

Three Fluid partials carry the pattern every facet and control is built
from; look at them before writing a new one.

.. _templates-facet:

``Latch/Facet``
---------------

The shell every facet renders in: a native ``<details>`` disclosure with the
facet's label as its ``<summary>`` and the facet's own form rendered inside,
passed in as ``body`` (using ``contentAs="body"``). Using the native
disclosure element rather than a scripted collapse is what makes a facet
panel open, close and announce its state correctly with no JavaScript at
all — a scripted toggle would leave the panel's controls unreachable when
the client module does not run.

Arguments: ``facet``, ``state``, ``body``. A facet already in use (has a
selected value) renders open by default, so its selection is visible on
arrival.

.. _templates-optionlist:

``Latch/OptionList``
---------------------

The shared body of every option-based facet (plain options, single-select,
toggle, and the prefix-grouped variant, one group at a time), so that every
facet ``partialName`` this extension defines renders through one place:

:facet, state, ns, settings: passed down from the result facets loop
:inputType: ``checkbox`` (multi-select) or ``radio`` (single-select)
:filterBox: ``1`` to render the client-side "filter the options shown" input
:facetType: value for the rendered ``data-latch-facet-type`` attribute (``options``, ``single``, ``toggle``)
:options: the options to render; defaults to ``facet.options`` — the prefix-grouped partial passes one group's options at a time

Options beyond ``faceting.displayLimit`` (:ref:`configuration-faceting-display-limit`)
render inside a nested, native ``<details>`` ("show more"), which opens
without any script when it contains a selected value, so a selected option
is never hidden from view even before the client module runs.

.. _templates-state:

``Latch/State``
---------------

The hidden state every form posts alongside its own control — the plugin
id (``latch_plugin``), plus the current query, sort and active filters, so that a POST to any one
facet's form carries the state of every *other* facet, sorting and paging
control as well. Arguments:

:state: the resolved state array (see below)
:ns: the plugin's request namespace. Always ``tx_solr``: the middlewares, the cache key and the permalinks read the arguments under that name, and the search page refuses to render under another (:ref:`known-limitations-plugin-namespace`)
:excludeFacet: a facet name whose own values the calling form expresses itself (its own checkboxes), so they are not duplicated as hidden inputs
:excludeFlat: one ``facet:value`` pair to leave out (used by a "remove this filter" chip)
:excludeQ: ``1`` when the calling form carries its own ``q`` (the search box itself)
:excludeSort: ``1`` when the calling form carries its own ``sort`` (the sorting control)
:excludeFilters: ``1`` to carry no filters at all. The search box passes it unless EXT:solr's ``plugin.tx_solr.search.keepExistingParametersForNewSearches`` is on (``state.keepFilters``), so a fresh query resets the filters by default, as EXT:solr's own form does

The state itself — the current query, sort,
plugin identity, the active filters in EXT:solr's own ``facet:value``
form, ``droppedQ``, a term the free-text guard left out of this request
(``''`` otherwise), and ``keepFilters`` — is resolved once per rendered result set by the
``latch:searchState`` ViewHelper and passed down as a single ``state``
variable; every partial above reads from it rather than resolving anything
itself.

.. _templates-client-hooks:

Client hooks
=============

The client module (:ref:`templates-client`) binds to plain ``data-*``
attributes in the rendered markup rather than to classes, so that a site's
own CSS classes never accidentally change what the client considers "its"
elements. The attributes that define the contract between the server-rendered
markup and the client:

``data-latch-root``
   Marks the root element of one plugin instance's rendering. The client
   only ever looks inside a ``data-latch-root`` element for the rest of these
   attributes, so two result plugins on one page never interfere with each
   other.

``data-latch-region="facets"`` / ``data-latch-region="results"``
   Marks the parts of the markup the client replaces after a background
   POST. The server always renders both regions in full; the client's job is
   only to swap the region of a given name in the current DOM for the same
   named region in the freshly fetched HTML. The two names are what the
   shipped layout uses, not a fixed set: a site that arranges the page
   differently — the form in a band, the sorting in a toolbar, the facets
   in a drawer — overrides ``Layouts/Split.html`` and
   ``Templates/Search/Results.html`` and gives each block that must update
   a ``data-latch-region`` of its own name; the client swaps every region it
   finds in both documents, whatever they are called.

``data-latch-announce``
   Marks the live region (``role="status"``) that receives a short,
   screen-reader-announced summary after each background update — result
   count changes, filters applied, and similar.

``data-latch-autosubmit``
   Marks a control (the sorting ``<select>``, the per-page ``<select>``)
   that the client submits its enclosing form for on ``change``, instead of
   requiring an explicit submit click. Present purely as progressive
   enhancement: without the client, the control's own visible submit button
   still works.

``data-latch-suggest``
   Marks a text ``<input>`` that the client turns into an ARIA 1.2 combobox
   backed by the autocomplete endpoint (:ref:`events-suggest`). Any number of
   inputs on a page can carry this attribute, most commonly the header
   search box that is not itself part of a result plugin's rendering.

``data-latch-share``
   Marks the permalink "share" form (see :ref:`permalinks`); the client
   intercepts its submission to request the permalink URL in the background
   and show a copyable field instead of navigating away.

The shipped partials use further, more specific ``data-latch-*`` attributes
(per-facet-type hooks, the filter box, pagination and so on). A site needs
them only when it replaces one of those partials outright; all of them are
listed in :ref:`reference-data-attributes`.

Two more ViewHelpers help such a replacement. ``latch:pluginId()`` gives the
plugin's id for markup rendered before a result set exists, such as the
layout's root element. ``latch:fieldStats(field: facet.field)`` gives the
minimum and maximum of a numeric field, scoped like the search, for a range
widget (:ref:`reference-viewhelpers`).

.. _templates-look:

Look and theming
==================

The rendered markup keeps EXT:solr 14's own Bootstrap 5 classes (``card``,
``list-group``, ``form-control``, ``btn`` and so on), so a site that already
loads Bootstrap gets a consistent look without any extra work from this
extension. On top of that, the shipped stylesheet adds a small, deliberately
**zero-specificity** layout — written with the ``:where()`` selector — that
makes the search usable on a site that does not load Bootstrap at all,
without ever needing an ``!important`` or a specificity fight to override
it.

No separate theme is shipped, and none is planned: theming is entirely
through CSS custom properties, which the stylesheet reads with fallbacks and
a site sets from its own design tokens, typically on ``:root`` or on
``[data-latch-root]``. The defaults are declared with ``:where(:root)``, which
has zero specificity, so a site's own ``:root`` rule wins regardless of
stylesheet order. Lengths are in ``em``, never ``rem``, so the layout keeps
its proportions on sites that shrink the root font size (the common
``html { font-size: 62.5% }``):

.. list-table::
   :header-rows: 1
   :widths: 25 35 40

   * - Custom property
     - Default
     - Used for
   * - ``--latch-accent``
     - ``#0b5cad``
     - Primary accent (focus rings, active state)
   * - ``--latch-text``
     - ``inherit``
     - Body text colour
   * - ``--latch-muted``
     - ``#5c6670``
     - Secondary/muted text
   * - ``--latch-surface``
     - ``#fff``
     - Panel and popup background
   * - ``--latch-border``
     - ``#c9d1d9``
     - Borders and dividers
   * - ``--latch-focus``
     - ``#0b5cad``
     - Focus outline colour
   * - ``--latch-radius``
     - ``.375em``
     - Corner radius
   * - ``--latch-gap``
     - ``.5em``
     - Spacing between elements
   * - ``--latch-popup-shadow``
     - ``0 .25em .75em rgb(0 0 0 / .15)``
     - Suggest popup drop shadow
   * - ``--latch-popup-z``
     - ``1000``
     - Suggest popup stacking order
   * - ``--latch-highlight``
     - ``#e8f0fb``
     - Highlighted/active background

A site maps its own design tokens onto these properties in its own
stylesheet; there is no configuration switch for the look beyond that.

.. _templates-assets:

Assets
=======

The stylesheet and script are registered with TYPO3's ``AssetCollector``
only from the layouts this extension ships, under the fixed identifier
``solr-stateful-search`` — so they load on a page precisely when that page
actually renders this extension's markup, never site-wide. A site that needs
to replace one of them registers its own file under the same identifier
before this extension's layout runs, or removes either one explicitly with
``AssetCollector::removeStyleSheet('solr-stateful-search')`` /
``removeJavaScript('solr-stateful-search')``.

.. _templates-client:

Client behaviour and progressive enhancement
==============================================

**Everything described in this manual works with JavaScript disabled.**
Every facet, the search box, sorting, pagination, the per-page selector and
permalink sharing are plain HTML forms that a browser submits and TYPO3
answers with a full page; the "no-JS round trip" for every facet type is
covered by this extension's own functional test suite, not merely assumed.

Where the client module is present and runs, the same POST happens in the
background instead: the response's named regions
(:ref:`templates-client-hooks`) are swapped into the current page,
disclosure state (which facet panels are open) is preserved across the
swap, and a short summary is announced through the live region. If a
background request fails or the server answers with something the client
does not recognise (for instance because the module and the server have
drifted apart after only one side was upgraded), the client falls back to
submitting the form natively rather than showing a broken state.

Browser support follows the features the module actually uses — ES2022
modules, the ``:has()`` CSS selector, ``HTMLFormElement.requestSubmit()``,
``SubmitEvent.submitter`` and ``CSS.escape()`` — which in practice means
current Chromium and Firefox, and Safari 16.4 or later. Older browsers are
not specially detected or excluded; they simply never enhance, and fall back
to the plain form behaviour, which is not a degraded experience so much as
the baseline one.
