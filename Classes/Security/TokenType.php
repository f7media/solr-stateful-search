<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Security;

/**
 * What a token is allowed to prove. Each type has its own derived keys and its own `typ`
 * claim, so a token minted for one purpose cannot be presented for another.
 *
 * @internal
 */
enum TokenType: string
{
    /**
     * Proves a free-text term was offered by this site's suggester. Minted by the tokenless
     * suggest endpoint, so it proves nothing about where a request comes from.
     */
    case Suggestion = 'suggestion';
}
