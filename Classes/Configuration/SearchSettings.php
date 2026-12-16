<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Configuration;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;

/**
 * Typed reader of `plugin.tx_solrstatefulsearch.settings` for the current page.
 *
 * Per-page TypoScript, unlike {@see ExtensionSettings}: the guard and the free-text mode follow
 * the rollout, so they can differ between pages of one site. Without `frontend.typoscript` on the
 * request (before `prepare-tsfe-rendering`), every switch reads as off.
 *
 * So does a request whose TypoScript carries no computed setup. TYPO3 computes the setup only when
 * a page is rendered or carries a USER_INT; a page the page cache serves without one has none, and
 * `getSetupArray()` throws. EXT:solr's results plugin is a USER_INT, so such a page is no search
 * page, and defaults are the right answer — not a 500 on every content page that receives a stray
 * `?tx_solr[q]=` link.
 *
 * @internal
 */
final readonly class SearchSettings
{
    public const string FREE_TEXT_SUGGEST = 'suggest';

    public const string FREE_TEXT_OPEN = 'open';

    /** Permalink slugs: the readable text of the state in front of the key. */
    public const string SLUG_SPEAKING = 'speaking';

    /** Permalink slugs: the key alone. */
    public const string SLUG_HASH = 'hash';

    public const int DEFAULT_CLIENT_BUDGET_LIMIT = 60;

    /** Seconds. */
    public const int DEFAULT_CLIENT_BUDGET_INTERVAL = 60;

    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /**
     * @param string|null $invalidFreeTextMode The configured `freeText.mode` when it is neither
     *        `open` nor `suggest`; such a value reads as `suggest`, and the free-text guard logs
     *        it. An absent value is not invalid: it is the default, `open`.
     * @param list<string> $permalinkSlugFacets Facets whose values appear in a speaking slug;
     *        empty = every facet of a readable type ({@see \F7Media\SolrStatefulSearch\Permalink\PermalinkTextBuilder}).
     */
    private function __construct(
        public bool $guardEnabled,
        public int $redirectStatus,
        public string $freeTextMode,
        public ?string $invalidFreeTextMode,
        public bool $permalinksEnabled,
        public string $permalinkSlug,
        public array $permalinkSlugFacets,
        public bool $freeTextNoindex = false,
        public bool $clientBudgetEnabled = false,
        public int $clientBudgetLimit = self::DEFAULT_CLIENT_BUDGET_LIMIT,
        public int $clientBudgetInterval = self::DEFAULT_CLIENT_BUDGET_INTERVAL,
    ) {
    }

    public static function fromRequest(ServerRequestInterface $request): self
    {
        $frontendTypoScript = $request->getAttribute('frontend.typoscript');
        $settings = $frontendTypoScript instanceof FrontendTypoScript && $frontendTypoScript->hasSetup()
            ? ($frontendTypoScript->getSetupArray()['plugin.']['tx_solrstatefulsearch.']['settings.'] ?? [])
            : [];
        $settings = is_array($settings) ? $settings : [];

        $legacy = is_array($settings['legacyArguments.'] ?? null) ? $settings['legacyArguments.'] : [];
        $freeText = is_array($settings['freeText.'] ?? null) ? $settings['freeText.'] : [];
        $permalinks = is_array($settings['permalinks.'] ?? null) ? $settings['permalinks.'] : [];
        $budget = is_array($settings['clientBudget.'] ?? null) ? $settings['clientBudget.'] : [];
        $limit = is_numeric($budget['limit'] ?? null) ? (int)$budget['limit'] : 0;
        $interval = is_numeric($budget['interval'] ?? null) ? (int)$budget['interval'] : 0;

        $status = is_numeric($legacy['redirectStatus'] ?? null) ? (int)$legacy['redirectStatus'] : 302;
        $mode = $freeText['mode'] ?? null;
        // `open` is the default and the only word that opens the gate; anything else that is not
        // `suggest` is a typo, and a typo must fail closed rather than silently remove the gate.
        $validMode = $mode === null || $mode === '' || $mode === self::FREE_TEXT_OPEN || $mode === self::FREE_TEXT_SUGGEST;
        $slugFacets = is_array($permalinks['slug.'] ?? null) ? ($permalinks['slug.']['facets'] ?? '') : '';

        return new self(
            (bool)(int)($legacy['guard'] ?? 0),
            in_array($status, self::REDIRECT_STATUSES, true) ? $status : 302,
            $mode === null || $mode === '' || $mode === self::FREE_TEXT_OPEN ? self::FREE_TEXT_OPEN : self::FREE_TEXT_SUGGEST,
            $validMode ? null : (is_scalar($mode) ? (string)$mode : gettype($mode)),
            (bool)(int)($permalinks['enable'] ?? 0),
            ($permalinks['slug'] ?? null) === self::SLUG_HASH ? self::SLUG_HASH : self::SLUG_SPEAKING,
            array_values(array_filter(array_map('trim', explode(',', is_string($slugFacets) ? $slugFacets : '')), static fn (string $name): bool => $name !== '')),
            (bool)(int)($freeText['noindex'] ?? 0),
            (bool)(int)($budget['enabled'] ?? 0),
            $limit > 0 ? $limit : self::DEFAULT_CLIENT_BUDGET_LIMIT,
            $interval > 0 ? $interval : self::DEFAULT_CLIENT_BUDGET_INTERVAL,
        );
    }
}
