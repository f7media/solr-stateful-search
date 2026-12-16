// Wire names shared with the server (Classes/Http/Protocol.php) and the limits the suggest
// endpoint enforces (Classes/Endpoint/SuggestHandler.php). Tests/Unit/Http/ClientProtocolTest.php
// asserts that both sides agree.

export const ACTION_HEADER = 'X-Latch-Action';
export const ACTION_SEARCH_HTML = 'search-html';
export const ACTION_SUGGEST = 'suggest';
export const ACTION_PERMALINK = 'permalink';

export const PLUGIN_FIELD = 'latch_plugin';
export const SUGGESTION_FIELD = 'latch_suggestion';
export const ACTION_FIELD = 'latch_action';

export const SUGGEST_MIN_PREFIX_LENGTH = 2;
