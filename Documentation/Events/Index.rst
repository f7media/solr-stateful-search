.. include:: /Includes.rst.txt

.. _events:

======
Events
======

The extension exposes six PSR-14 events as its extension points. Register a
listener with the ``#[AsEventListener]`` attribute; TYPO3 discovers it
automatically, no ``Services.yaml`` entry is required.

.. _events-before-search-request-is-handled:

``BeforeSearchRequestIsHandledEvent``
=======================================

:Namespace: ``F7Media\SolrStatefulSearch\Event\BeforeSearchRequestIsHandledEvent``
:Dispatched: before this extension handles any search request — a state POST
   from one of its rendered forms, an endpoint action (``search-html``,
   ``suggest``, ``permalink``), or a GET that costs a search: a
   ``?tx_solr[q]=`` deep link (``search-get``) and a permalink
   (``permalink-get``). Runs before the result cache, so a listener's
   decision also applies to a request the cache could otherwise have
   answered directly.
:Stoppable: yes

This is the :term:`admission`-control extension point named throughout this manual
(:ref:`introduction-threat-model`, :ref:`hardening`). A listener that decides
the request must not proceed — a rate limiter over its quota, a bot
challenge, a firewall verdict — calls ``setResponse()`` with the response to
return (a ``429``, a challenge page, or similar); the extension does not run
that request any further, cache included.

The event carries the request and ``$action``: the requested endpoint action
(``search-html``, ``suggest`` or ``permalink``), ``search-get`` or
``permalink-get`` for the two kinds of GET, or ``null`` for a plain form
POST that carries no action header. A GET gets no origin check — a shared
permalink opened from anywhere is what permalinks are for — so a listener
that budgets GETs should do so by client, not by origin.

.. code-block:: php

   <?php

   declare(strict_types=1);

   namespace Vendor\Extension\EventListener;

   use F7Media\SolrStatefulSearch\Event\BeforeSearchRequestIsHandledEvent;
   use TYPO3\CMS\Core\Attribute\AsEventListener;

   final readonly class SearchAdmissionControl
   {
       #[AsEventListener]
       public function __invoke(BeforeSearchRequestIsHandledEvent $event): void
       {
           if ($this->isOverQuota($event->request)) {
               $event->setResponse(
                   $this->responseFactory->createResponse(429),
               );
           }
       }
   }

.. _events-should-cache-search-result:

``ShouldCacheSearchResultEvent``
==================================

:Namespace: ``F7Media\SolrStatefulSearch\Event\ShouldCacheSearchResultEvent``
:Dispatched: before the result cache is consulted for a request that is
   otherwise eligible for caching. The built-in exclusions — a logged-in
   frontend or backend user, preview, workspace context, the core cache
   instruction, an unkeyed frontend-session value, a CSP nonce having been
   used — have already been applied when this fires.
:Stoppable: no

A listener that knows the response depends on something the cache key does
not capture — a cookie the page reads directly, a header, an A/B test
bucket — calls ``disableCaching()`` to make the request uncacheable for this
one response, without disabling the result cache generally.

.. code-block:: php

   #[AsEventListener]
   public function __invoke(ShouldCacheSearchResultEvent $event): void
   {
       if ($event->request->getCookieParams()['ab_bucket'] ?? null) {
           $event->disableCaching();
       }
   }

.. _events-modify-result-cache-key:

``ModifyResultCacheKeyEvent``
================================

:Namespace: ``F7Media\SolrStatefulSearch\Event\ModifyResultCacheKeyEvent``
:Dispatched: while the result cache key is being built, carrying the parts
   it is built from so far (canonical :term:`search state`, routed page/site/
   language, and so on).
:Stoppable: no

Add a part for any input outside the search state that changes the rendered
response and is not already covered — a device class read from a header, a
feature flag. Call ``addPart(string $name, string|int|bool $value)``; parts
are hashed as a whole, so existing parts should not be relied on to still be
present individually, only that removing this listener's own part is the
only thing that changes what it contributed.

.. code-block:: php

   #[AsEventListener]
   public function __invoke(ModifyResultCacheKeyEvent $event): void
   {
       $event->addPart('device', $this->deviceClassifier->classify($event->request));
   }

.. _events-modify-allowed-query-arguments:

``ModifyAllowedQueryArgumentsEvent``
======================================

:Namespace: ``F7Media\SolrStatefulSearch\Event\ModifyAllowedQueryArgumentsEvent``
:Dispatched: by the legacy argument guard, carrying the ``tx_solr`` keys a
   GET request is currently allowed to keep; every other key is the legacy
   grammar and is stripped. The default is ``q`` only
   (:ref:`configuration-legacy-arguments`).
:Stoppable: no

A site that needs one further deep-linkable ``tx_solr`` argument — knowing
that every allowed key is cHash-exempt, so each distinct value it carries is
another uncached render of the search plugin — adds it with ``allow(string
$argument)``.

.. code-block:: php

   #[AsEventListener]
   public function __invoke(ModifyAllowedQueryArgumentsEvent $event): void
   {
       $event->allow('someSiteSpecificArgument');
   }

.. _events-free-text-term-rejected:

``FreeTextTermRejectedEvent``
================================

:Namespace: ``F7Media\SolrStatefulSearch\Event\FreeTextTermRejectedEvent``
:Dispatched: in ``suggest`` free-text mode
(:ref:`configuration-free-text-mode`), when a query term was neither backed
by a :term:`suggestion token` nor found in the index vocabulary and was dropped from
the search.
:Stoppable: no — notification only; a listener cannot change the outcome.

Carries the request and the rejected ``$term``, for logging or metrics.

.. code-block:: php

   #[AsEventListener]
   public function __invoke(FreeTextTermRejectedEvent $event): void
   {
       $this->logger->info('Free-text term dropped', ['term' => $event->term]);
   }

.. _events-search-arguments-stripped:

``SearchArgumentsStrippedEvent``
===================================

:Namespace: ``F7Media\SolrStatefulSearch\Event\SearchArgumentsStrippedEvent``
:Dispatched: when a guard removes ``tx_solr`` keys from a request. The
   ``$reason`` says which one:

   ``StripReason::Legacy``
      The legacy argument guard removed keys of the :term:`legacy grammar`. On GET
      the visitor is then redirected to the cleaned URL; on a :term:`state POST` the
      keys are dropped from the body before it reaches EXT:solr's controller.
   ``StripReason::Malformed``
      The argument shape guard dropped a key whose value has a shape
      EXT:solr's controller would throw on (``tx_solr[q][]=…``, a nested
      ``filter`` entry). The request then renders without it and the
      response carries ``X-Latch-Legacy-Arguments: malformed``.
:Stoppable: no — notification only.

Carries the request, ``$strippedArguments`` (the list of top-level
``tx_solr`` keys that were removed) and ``$reason``.

.. code-block:: php

   #[AsEventListener]
   public function __invoke(SearchArgumentsStrippedEvent $event): void
   {
       $this->logger->notice('tx_solr arguments stripped', [
           'arguments' => $event->strippedArguments,
           'reason' => $event->reason->value,
       ]);
   }

.. _events-suggest:

The suggest endpoint
======================

The autocomplete endpoint (``POST`` to the search page with
``X-Latch-Action: suggest``) needs nothing from the page that rendered the search box, because a header
search box usually sits in a cached page shell.
It is scoped to the requesting page's own TypoScript configuration
and, in ``suggest`` free-text mode, hands back a per-term suggestion token
that the free-text guard accepts in place of a vocabulary check
(:ref:`configuration-free-text-mode`). ``BeforeSearchRequestIsHandledEvent``
still fires for it with ``$action === 'suggest'``, so the same admission
control applies to autocomplete requests as to searches.
