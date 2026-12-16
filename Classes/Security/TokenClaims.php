<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Security;

use F7Media\SolrStatefulSearch\Exception\TokenInvalidException;

/**
 * The claims inside a token.
 *
 * Where and when the token was minted, and the term it vouches for. It is not access control.
 *
 * @internal
 */
final readonly class TokenClaims
{
    /**
     * @param string $term The term the suggester offered.
     */
    public function __construct(
        public TokenType $type,
        public int $issuedAt,
        public string $siteIdentifier,
        public int $pageId,
        public int $languageId,
        public string $term = '',
    ) {
    }

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'typ' => $this->type->value,
            'iat' => $this->issuedAt,
            'site' => $this->siteIdentifier,
            'page' => $this->pageId,
            'lang' => $this->languageId,
            'term' => $this->term,
        ];
    }

    /**
     * @param array<mixed> $claims
     * @throws TokenInvalidException When a claim is missing or has the wrong type.
     */
    public static function fromArray(array $claims): self
    {
        $type = TokenType::tryFrom(is_string($claims['typ'] ?? null) ? $claims['typ'] : '');

        if ($type === null
            || !is_int($claims['iat'] ?? null)
            || !is_string($claims['site'] ?? null)
            || !is_int($claims['page'] ?? null)
            || !is_int($claims['lang'] ?? null)
            || !is_string($claims['term'] ?? null)
        ) {
            throw new TokenInvalidException('Token payload is incomplete', 1790238301);
        }

        return new self($type, $claims['iat'], $claims['site'], $claims['page'], $claims['lang'], $claims['term']);
    }
}
