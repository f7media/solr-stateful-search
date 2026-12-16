<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Http;

/**
 * Every name that crosses the wire between the rendered page, the client and the middlewares.
 *
 * One place, so a rename cannot leave a middleware checking a field the templates no longer
 * send. The templates and the client read the same names; a change here is a change to the
 * published protocol and belongs in the changelog.
 */
final class Protocol
{
    /** EXT:solr's plugin namespace, which this extension reads but never renames. */
    public const string NAMESPACE = 'tx_solr';

    /**
     * Hidden form field naming the plugin instance that rendered the form (tt_content uid). Client
     * input: verified against the routed page wherever it selects a plugin's configuration.
     */
    public const string PLUGIN_FIELD = 'latch_plugin';

    /** Form field carrying a suggestion token for the free-text term the visitor picked. */
    public const string SUGGESTION_FIELD = 'latch_suggestion';

    /** Range facet fields, composed into `<facet>:<from>-<to>` by RangeArgumentNormalizerMiddleware. */
    public const string RANGE_FACET_FIELD = 'latch_range_facet';
    public const string RANGE_FROM_FIELD = 'latch_range_from';
    public const string RANGE_TO_FIELD = 'latch_range_to';
    public const string RANGE_MIN_FIELD = 'latch_range_min';
    public const string RANGE_MAX_FIELD = 'latch_range_max';
    /** `numeric` (default) or `date`: how RangeArgumentNormalizerMiddleware reads the bounds. */
    public const string RANGE_KIND_FIELD = 'latch_range_kind';

    /** Request header selecting an endpoint action on the search page URL. */
    public const string ACTION_HEADER = 'X-Latch-Action';
    public const string ACTION_SEARCH_HTML = 'search-html';
    public const string ACTION_SUGGEST = 'suggest';
    public const string ACTION_PERMALINK = 'permalink';

    /**
     * `$action` values of BeforeSearchRequestIsHandledEvent for GET requests that cost a search: a
     * `tx_solr` deep link and a permalink. Never sent by a client — there is no header on a GET —
     * only named, so a listener can budget them or leave them alone by action.
     */
    public const string ACTION_SEARCH_GET = 'search-get';
    public const string ACTION_PERMALINK_GET = 'permalink-get';

    /**
     * Body field naming the action for a form posted without JavaScript (no header possible). Only
     * the permalink action is accepted this way; its answer is a redirect to the new permalink.
     */
    public const string ACTION_FIELD = 'latch_action';

    /** Query parameter carrying a permalink slug. Outside `tx_solr`, so cHash-relevant. */
    public const string PERMALINK_PARAMETER = 'latch_p';

    /** Diagnostic response header of the result cache, with its values. */
    public const string HEADER_CACHE = 'X-Latch-Cache';
    public const string CACHE_HIT = 'hit';
    public const string CACHE_MISS = 'miss';
    public const string CACHE_BYPASS = 'bypass';

    /** Diagnostic response header of the argument guards, with its values. */
    public const string HEADER_LEGACY_ARGUMENTS = 'X-Latch-Legacy-Arguments';
    public const string LEGACY_STRIPPED = 'stripped';
    public const string LEGACY_MALFORMED = 'malformed';
    public const string LEGACY_REFUSED = 'refused';

    /** Diagnostic response header of the free-text guard, with its value. */
    public const string HEADER_FREE_TEXT = 'X-Latch-Free-Text';
    public const string FREE_TEXT_DROPPED = 'dropped';

    /**
     * Response header of EXT:solr's own suggest endpoint (typeNum 7384) once this extension has
     * retired it. Set from TypoScript (`setup.typoscript`), named here so the wire surface has one
     * home.
     */
    public const string HEADER_SUGGEST = 'X-Latch-Suggest';
    public const string SUGGEST_RETIRED = 'retired';

    /** Codes of the JSON error answers (`{"error": "<code>"}`) of the endpoint actions. */
    public const string ERROR_UNKNOWN_ACTION = 'unknown-action';
    public const string ERROR_NOT_A_SEARCH_PAGE = 'not-a-search-page';
    public const string ERROR_CROSS_ORIGIN = 'cross-origin';
    public const string ERROR_PERMALINKS_DISABLED = 'permalinks-disabled';
    public const string ERROR_STATE_TOO_LARGE = 'state-too-large';

    /**
     * `tx_solr` keys a state POST may carry: the arguments EXT:solr's SearchController reads for
     * a search. Anything else in a POST body is dropped before the vendor controller sees it.
     */
    public const array POST_ARGUMENTS = ['q', 'filter', 'page', 'sort', 'resultsPerPage'];

    /**
     * Every top-level body field a form of this extension posts. A body carrying any other field
     * is another plugin's input on the same page, or a probe; the result cache stores and serves
     * nothing for it, because that field may change the render without changing the key.
     */
    public const array BODY_FIELDS = [
        self::NAMESPACE,
        self::PLUGIN_FIELD,
        self::SUGGESTION_FIELD,
        self::RANGE_FACET_FIELD,
        self::RANGE_FROM_FIELD,
        self::RANGE_TO_FIELD,
        self::RANGE_MIN_FIELD,
        self::RANGE_MAX_FIELD,
        self::RANGE_KIND_FIELD,
        self::ACTION_FIELD,
    ];

    /**
     * `tx_solr` keys a GET may keep on a page this extension renders. Only the free-text query:
     * it is guarded by FreeTextGuardMiddleware in suggest mode and is the one useful deep link. Everything
     * else is the combinatorial grammar this extension closes; ModifyAllowedQueryArgumentsEvent
     * can widen the list per site.
     */
    public const array GET_ARGUMENTS = ['q'];
}
