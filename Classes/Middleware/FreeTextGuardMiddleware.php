<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Middleware;

use F7Media\SolrStatefulSearch\Configuration\SearchSettings;
use F7Media\SolrStatefulSearch\Event\FreeTextTermRejectedEvent;
use F7Media\SolrStatefulSearch\Exception\SecurityException;
use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\QueryArguments;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\Search\FreeTextVocabulary;
use F7Media\SolrStatefulSearch\Search\PluginRecordFinder;
use F7Media\SolrStatefulSearch\Security\RequestBinding;
use F7Media\SolrStatefulSearch\Security\TokenService;
use F7Media\SolrStatefulSearch\Security\TokenType;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * In `settings.freeText.mode = suggest`, lets `tx_solr[q]` search only when the index contains it.
 *
 * In: a GET or POST carrying `tx_solr[q]`, optionally with `latch_suggestion`.
 *
 * Out: with a suggestion token bound to this site and language, `q` becomes the token's term.
 * Without one, the term passes when {@see FreeTextVocabulary::admits()} it. Otherwise `q` is
 * dropped, the term is the request attribute {@see ATTRIBUTE_DROPPED_TERM}, the response says
 * `X-Latch-Free-Text: dropped`, and {@see FreeTextTermRejectedEvent} fires. `open` mode passes
 * every request through.
 *
 * @see Documentation/Developer/Architecture.rst, section "The free-text guard"
 * @internal
 */
final readonly class FreeTextGuardMiddleware implements MiddlewareInterface
{
    /**
     * Request attribute carrying a dropped term, so the page can say what happened: results
     * without the visitor's word and an empty field, with no explanation, read as a broken search.
     */
    public const string ATTRIBUTE_DROPPED_TERM = 'solr_stateful_search.droppedTerm';

    public function __construct(
        private TokenService $tokenService,
        private RequestBinding $binding,
        private FreeTextVocabulary $vocabulary,
        private PluginRecordFinder $pluginRecordFinder,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $this->guard($request, $handler);
        $arguments = SearchArguments::fromRequest($request);
        $query = $arguments->queryArguments['q'] ?? null;

        // A term in the URL makes a URL per term. A permalink is a deliberate, stored address.
        return $arguments->isGetOrHead && is_string($query) && trim($query) !== '' && $arguments->permalinkSlug === ''
            && SearchSettings::fromRequest($request)->freeTextNoindex
            ? $response->withHeader('X-Robots-Tag', 'noindex, follow')
            : $response;
    }

    private function guard(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $arguments = SearchArguments::fromRequest($request);
        $fromBody = $arguments->isStatePost();
        $searchArguments = $fromBody ? $arguments->bodyArguments : $arguments->queryArguments;
        $query = is_string($searchArguments['q'] ?? null) ? trim($searchArguments['q']) : '';

        if ($searchArguments === null || $query === '') {
            return $handler->handle($request);
        }

        $settings = SearchSettings::fromRequest($request);

        if ($settings->invalidFreeTextMode !== null) {
            // Per request that carries a query, until the constant is fixed: a misconfigured
            // gate must show up in the log, and these are the requests it affects.
            $this->logger->warning('plugin.tx_solrstatefulsearch.settings.freeText.mode is "{mode}", which is neither "open" nor "suggest"; treating it as "suggest".', ['mode' => $settings->invalidFreeTextMode]);
        }

        if ($settings->freeTextMode !== SearchSettings::FREE_TEXT_SUGGEST) {
            return $handler->handle($request);
        }

        $fromToken = $fromBody ? $this->termFromSuggestionToken($arguments) : null;

        if ($fromToken !== null) {
            // Trust the token's own term over the posted string — they should agree, and if they
            // do not, the token is the one that was actually authorised.
            $searchArguments['q'] = $fromToken;

            return $handler->handle($this->withSearchArguments($request, $searchArguments, $fromBody));
        }

        // The vocabulary of the plugin that rendered the form, when the posted id names a results
        // plugin on this page; the page's TypoScript scope otherwise (a GET deep link, a header
        // search box, a made-up id).
        $pluginId = $fromBody ? $this->pluginRecordFinder->verifiedOnPage($arguments->postedPluginId ?? 0, $arguments->pageId) : 0;

        if ($this->vocabulary->admits($request, $pluginId, $query)) {
            return $handler->handle($request);
        }

        $this->eventDispatcher->dispatch(new FreeTextTermRejectedEvent($request, $query));

        unset($searchArguments['q']);

        return $handler->handle($this->withSearchArguments($request, $searchArguments, $fromBody)->withAttribute(self::ATTRIBUTE_DROPPED_TERM, $query))
            ->withHeader(Protocol::HEADER_FREE_TEXT, Protocol::FREE_TEXT_DROPPED);
    }

    private function termFromSuggestionToken(SearchArguments $arguments): ?string
    {
        if ($arguments->suggestionToken === '') {
            return null;
        }

        try {
            $payload = $this->tokenService->verify($arguments->suggestionToken, TokenType::Suggestion);
        } catch (SecurityException) {
            return null;
        }

        if (!$this->binding->isBoundTo($payload, $arguments)) {
            return null;
        }

        return $payload->term !== '' ? $payload->term : null;
    }

    /**
     * @param array<array-key, mixed> $searchArguments
     */
    private function withSearchArguments(ServerRequestInterface $request, array $searchArguments, bool $inBody): ServerRequestInterface
    {
        return $inBody
            ? QueryArguments::withBodySearchState($request, $searchArguments)
            : QueryArguments::withSearchState($request, $searchArguments);
    }
}
