<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Support;

use F7Media\SolrStatefulSearch\Search\PluginRecordFinder;

/**
 * Answers {@see verifiedOnPage()} from a fixed list of plugin ids instead of the database, and
 * counts the calls.
 */
readonly class StubPluginRecordFinder extends PluginRecordFinder
{
    /** @var \ArrayObject<int, int> Holds the call count at key 0 (a readonly class cannot hold a mutable int). */
    private \ArrayObject $calls;

    /**
     * @param list<int> $verifiedIds Plugin ids that count as results plugins of the routed page.
     */
    public function __construct(private array $verifiedIds = [12, 13])
    {
        $this->calls = new \ArrayObject([0]);
    }

    public function verifiedOnPage(int $pluginId, int $pageId): int
    {
        $this->calls[0]++;

        return in_array($pluginId, $this->verifiedIds, true) ? $pluginId : 0;
    }

    public function callCount(): int
    {
        return (int)$this->calls[0];
    }
}
