<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatched when the result cache key is built, with the parts it is built from.
 *
 * A listener adds a part for any input that changes the rendered result and is not already in
 * the key (a device class, a feature flag). Parts are hashed as a whole; existing parts should
 * not be removed, because each of them is there to keep two different renders apart.
 */
final class ModifyResultCacheKeyEvent
{
    /**
     * @param array<string, mixed> $parts
     */
    public function __construct(
        public readonly ServerRequestInterface $request,
        private array $parts,
    ) {
    }

    public function addPart(string $name, string|int|bool $value): void
    {
        $this->parts['custom:' . $name] = $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function getParts(): array
    {
        return $this->parts;
    }
}
