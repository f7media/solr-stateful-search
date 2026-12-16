<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Http;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

/**
 * The search-relevant facts of one request, read once: where it was routed, which `tx_solr`
 * arguments it carries in the query string and in the body, its tokens and its permalink slug.
 *
 * Routing facts come from the request attributes TYPO3 sets during page resolution, never from
 * anything the client sent, which is what makes them usable for binding a token to the request.
 * Only meaningful after `typo3/cms-frontend/prepare-tsfe-rendering`; before that the routing
 * attributes are absent and every id reads as 0.
 *
 * @internal
 */
final readonly class SearchArguments
{
    /**
     * @param array<array-key, mixed>|null $queryArguments `tx_solr` from the query string, null when absent.
     * @param array<array-key, mixed>|null $bodyArguments `tx_solr` from the parsed body, null when absent.
     * @param list<string> $foreignBodyFields Top-level body fields outside {@see Protocol::BODY_FIELDS}.
     * @param string $permalinkSlug `latch_p` from the routing arguments (a route enhancer mapping it
     *        to a path segment) or else the query string; '' when absent.
     */
    private function __construct(
        public bool $isPost,
        public bool $isGetOrHead,
        public string $siteIdentifier,
        public int $pageId,
        public string $pageType,
        public int $languageId,
        public ?array $queryArguments,
        public ?array $bodyArguments,
        public ?int $postedPluginId,
        public string $suggestionToken,
        public array $foreignBodyFields,
        public string $permalinkSlug,
    ) {
    }

    public static function fromRequest(ServerRequestInterface $request): self
    {
        $site = $request->getAttribute('site');
        $routing = $request->getAttribute('routing');
        $language = $request->getAttribute('language');
        $query = $request->getQueryParams();
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        return new self(
            $request->getMethod() === 'POST',
            in_array($request->getMethod(), ['GET', 'HEAD'], true),
            $site instanceof Site ? $site->getIdentifier() : '',
            $routing instanceof PageArguments ? $routing->getPageId() : 0,
            $routing instanceof PageArguments ? $routing->getPageType() : '0',
            $language instanceof SiteLanguage ? $language->getLanguageId() : 0,
            is_array($query[Protocol::NAMESPACE] ?? null) ? $query[Protocol::NAMESPACE] : null,
            is_array($body[Protocol::NAMESPACE] ?? null) ? $body[Protocol::NAMESPACE] : null,
            self::pluginId($body[Protocol::PLUGIN_FIELD] ?? null),
            is_string($body[Protocol::SUGGESTION_FIELD] ?? null) ? $body[Protocol::SUGGESTION_FIELD] : '',
            array_values(array_map('strval', array_diff(array_keys($body), Protocol::BODY_FIELDS))),
            self::permalinkSlug($routing, $query),
        );
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function permalinkSlug(mixed $routing, array $query): string
    {
        $value = $routing instanceof PageArguments ? $routing->get(Protocol::PERMALINK_PARAMETER) : null;
        $value ??= $query[Protocol::PERMALINK_PARAMETER] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * The posted plugin id: null when the field is absent, 0 when it is not a positive integer.
     */
    private static function pluginId(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', $value) === 1 ? (int)$value : 0;
    }

    public function hasQueryArguments(): bool
    {
        return $this->queryArguments !== null;
    }

    /**
     * A POST from one of this extension's forms, or one posing as it: `tx_solr` in the body, or the
     * plugin field. Both count, because a form can legitimately post no `tx_solr` at all — "remove
     * all filters" posts only the plugin field, a range form adds only the `latch_range_*` fields —
     * and those requests need admission and the cache as much as any other.
     */
    public function isStatePost(): bool
    {
        return $this->isPost && ($this->bodyArguments !== null || $this->postedPluginId !== null);
    }
}
