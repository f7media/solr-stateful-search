<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Endpoint;

use F7Media\SolrStatefulSearch\Configuration\SearchSettings;
use F7Media\SolrStatefulSearch\Http\JsonResponse;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\Search\FreeTextVocabulary;
use F7Media\SolrStatefulSearch\Search\SuggestProvider;
use F7Media\SolrStatefulSearch\Security\TokenService;
use JsonException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Answers the autocomplete POST (`X-Latch-Action: suggest`) with `{"suggestions": [...]}`.
 *
 * In `suggest` free-text mode each suggestion carries a token minted by
 * {@see TokenService::issueSuggestion()}: the client posts the token rather than the string, so a
 * query the server never offered cannot be forged. Someone who types a real word and presses Enter
 * without picking from the list is checked against the index instead
 * ({@see \F7Media\SolrStatefulSearch\Middleware\FreeTextGuardMiddleware}).
 *
 * ## Why it replaces EXT:solr's own endpoint
 *
 * EXT:solr's `tx_solr_suggest` is a PAGE type (`typeNum = 7384`) with `no_cache = 0`, so its
 * autocomplete is a crawlable GET: `?type=7384&tx_solr[queryString]=…`. Leaving that in place would
 * move the enumerable surface from the facets to the suggester — a smaller space, the size of the
 * vocabulary, but still an open one, and still a live Solr query per distinct prefix.
 *
 * @internal Not final only because tests replace it with a double.
 */
class SuggestHandler
{
    /** Shorter prefixes are not looked up. The client skips them too (`protocol.js`). */
    public const int MIN_PREFIX_LENGTH = 2;

    /** Longer input is not a prefix anyone types, and each suggest call is a Solr query. */
    public const int MAX_PREFIX_LENGTH = FreeTextVocabulary::MAX_TERM_LENGTH;

    public const int MAX_SUGGESTIONS = SuggestProvider::MAX_TERMS;

    public function __construct(
        private readonly SuggestProvider $suggestProvider,
        private readonly TokenService $tokenService,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
    ) {
    }

    public function suggest(ServerRequestInterface $request): ResponseInterface
    {
        $prefix = trim((string)($this->body($request)['q'] ?? ''));

        // Below the minimum a prefix matches most of the vocabulary, so the response would be
        // large, useless and a waste of a Solr round-trip.
        if (mb_strlen($prefix) < self::MIN_PREFIX_LENGTH || mb_strlen($prefix) > self::MAX_PREFIX_LENGTH) {
            return $this->json(['suggestions' => []]);
        }

        $arguments = SearchArguments::fromRequest($request);
        // Tokens only matter to the free-text guard; with the guard off, minting one per term per
        // keystroke would be encryption work nobody checks.
        $mintTokens = SearchSettings::fromRequest($request)->freeTextMode === SearchSettings::FREE_TEXT_SUGGEST;
        $suggestions = [];

        // Scoped by the page's TypoScript (plugin 0): the endpoint answers for whatever page the
        // search box sits on, and a client-named plugin id would be unverified input.
        foreach ($this->suggestProvider->suggest($request, 0, $prefix, self::MAX_SUGGESTIONS) as $term) {
            $suggestion = ['term' => $term];
            if ($mintTokens) {
                $suggestion['token'] = $this->tokenService->issueSuggestion($term, $arguments->siteIdentifier, $arguments->pageId, $arguments->languageId);
            }
            $suggestions[] = $suggestion;
        }

        return $this->json(['suggestions' => $suggestions]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(ServerRequestInterface $request): array
    {
        try {
            $decoded = json_decode((string)$request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // Also accept a plain form body, so the endpoint stays usable without JSON — the same
            // progressive-enhancement stance the facet forms take.
            $parsed = $request->getParsedBody();

            return is_array($parsed) ? $parsed : [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): ResponseInterface
    {
        return JsonResponse::create($this->responseFactory, $this->streamFactory, $data);
    }
}
