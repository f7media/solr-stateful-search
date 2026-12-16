<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatched by the legacy argument guard with the `tx_solr` keys a GET may keep: everything else
 * is the legacy grammar and is stripped.
 *
 * The default is `q` only. A site that needs a further deep-linkable argument adds it here —
 * knowing that every allowed key is cHash-free, so each distinct value is another uncached
 * render of the search plugin.
 */
final class ModifyAllowedQueryArgumentsEvent
{
    /**
     * @param list<string> $allowedArguments
     */
    public function __construct(
        public readonly ServerRequestInterface $request,
        private array $allowedArguments,
    ) {
    }

    public function allow(string $argument): void
    {
        if (!in_array($argument, $this->allowedArguments, true)) {
            $this->allowedArguments[] = $argument;
        }
    }

    /**
     * @return list<string>
     */
    public function getAllowedArguments(): array
    {
        return $this->allowedArguments;
    }
}
