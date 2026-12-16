<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Command;

/**
 * What one facet's round-trip probe posted, observed and concluded.
 *
 * @internal
 */
final readonly class ProbeResult
{
    private function __construct(
        public ProbeVerdict $verdict,
        public string $posted,
        public string $observed,
        public string $reason,
    ) {
    }

    public static function judged(bool $passed, string $posted, string $observed): self
    {
        return new self($passed ? ProbeVerdict::Pass : ProbeVerdict::Fail, $posted, $observed, '');
    }

    public static function skipped(string $reason): self
    {
        return new self(ProbeVerdict::Skip, '—', '—', $reason);
    }
}
