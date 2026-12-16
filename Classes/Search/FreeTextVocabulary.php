<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Search;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Whether a free-text term consists of words the index vocabulary contains.
 *
 * One rule for two callers: the free-text guard, which in `suggest` mode drops a term the
 * vocabulary does not admit, and the permalink URI builder, which puts a term into a URL's
 * readable text only when the vocabulary admits it — in every mode, because a URL on the site's
 * own domain is a publication, and what it publishes must come from the index rather than from
 * whoever holds a token.
 *
 * A term is admitted when it is within {@see MAX_TERM_LENGTH} characters and {@see MAX_TERM_WORDS}
 * words, and every word, normalised, is an indexed term in the plugin's scope
 * ({@see SuggestProvider::areIndexed()}). The limits are checked before Solr is asked: the lookup
 * costs one Solr query per word and runs on GET without any token, so an uncapped term would turn
 * one request into as many queries as the caller cares to type.
 *
 * @internal
 */
final readonly class FreeTextVocabulary
{
    public const int MAX_TERM_LENGTH = 100;

    public const int MAX_TERM_WORDS = 8;

    public function __construct(
        private SuggestProvider $suggestProvider,
    ) {
    }

    /**
     * @param int $pluginId The plugin whose scope defines the vocabulary; 0 = the page's TypoScript scope.
     */
    public function admits(ServerRequestInterface $request, int $pluginId, string $term): bool
    {
        if (mb_strlen($term) > self::MAX_TERM_LENGTH) {
            return false;
        }

        $words = self::words($term);

        return $words !== []
            && count($words) <= self::MAX_TERM_WORDS
            && $this->suggestProvider->areIndexed($request, $pluginId, $words);
    }

    /**
     * @return list<string>
     */
    private static function words(string $term): array
    {
        return preg_split('/ /', SuggestProvider::normalize($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
