<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Http;

use F7Media\SolrStatefulSearch\Endpoint\SuggestHandler;
use F7Media\SolrStatefulSearch\Http\Protocol;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The client's wire names and limits (`Build/src/js/protocol.js`) are the server's.
 */
final class ClientProtocolTest extends TestCase
{
    #[Test]
    public function theClientUsesTheServersWireNamesAndLimits(): void
    {
        $constants = $this->clientConstants();

        self::assertSame([
            'ACTION_HEADER' => Protocol::ACTION_HEADER,
            'ACTION_SEARCH_HTML' => Protocol::ACTION_SEARCH_HTML,
            'ACTION_SUGGEST' => Protocol::ACTION_SUGGEST,
            'ACTION_PERMALINK' => Protocol::ACTION_PERMALINK,
            'PLUGIN_FIELD' => Protocol::PLUGIN_FIELD,
            'SUGGESTION_FIELD' => Protocol::SUGGESTION_FIELD,
            'ACTION_FIELD' => Protocol::ACTION_FIELD,
            'SUGGEST_MIN_PREFIX_LENGTH' => (string)SuggestHandler::MIN_PREFIX_LENGTH,
        ], $constants);
    }

    /**
     * @return array<string, string>
     */
    private function clientConstants(): array
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/Build/src/js/protocol.js');
        preg_match_all("/^export const ([A-Z_]+) = '?([^';]*)'?;$/m", $source, $matches, PREG_SET_ORDER);

        $constants = [];
        foreach ($matches as $match) {
            $constants[$match[1]] = $match[2];
        }

        return $constants;
    }
}
