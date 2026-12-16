<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Security;

use F7Media\SolrStatefulSearch\Exception\TokenInvalidException;
use F7Media\SolrStatefulSearch\Security\TokenClaims;
use F7Media\SolrStatefulSearch\Security\TokenType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * {@see TokenService::verify()} feeds the decrypted claims straight into
 * {@see TokenClaims::fromArray()}; this is the validation an attacker who controls the
 * plaintext (a wrong-but-authenticated key, or a future format bug) would hit.
 */
final class TokenClaimsTest extends TestCase
{
    #[Test]
    public function toArrayAndFromArrayRoundTrip(): void
    {
        $payload = new TokenClaims(TokenType::Suggestion, 1_700_000_000, 'main', 12, 1, 'term');

        $restored = TokenClaims::fromArray($payload->toArray());

        self::assertEquals($payload, $restored);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function incompleteClaimsProvider(): array
    {
        $valid = [
            'typ' => 'suggestion',
            'iat' => 1_700_000_000,
            'site' => 'main',
            'page' => 12,
            'lang' => 1,
            'term' => '',
        ];

        return [
            'missing typ' => [self::without($valid, 'typ')],
            'unknown typ value' => [[...$valid, 'typ' => 'admin']],
            'missing iat' => [self::without($valid, 'iat')],
            'iat as string' => [[...$valid, 'iat' => '1700000000']],
            'iat as float' => [[...$valid, 'iat' => 1_700_000_000.0]],
            'missing site' => [self::without($valid, 'site')],
            'site as int' => [[...$valid, 'site' => 1]],
            'missing page' => [self::without($valid, 'page')],
            'page as string' => [[...$valid, 'page' => '12']],
            'missing lang' => [self::without($valid, 'lang')],
            'lang as string' => [[...$valid, 'lang' => '1']],
            'retired state typ' => [[...$valid, 'typ' => 'state']],
            'missing term' => [self::without($valid, 'term')],
            'term as int' => [[...$valid, 'term' => 0]],
            'empty array' => [[]],
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[Test]
    #[DataProvider('incompleteClaimsProvider')]
    public function malformedClaimsAreRejected(array $claims): void
    {
        $this->expectException(TokenInvalidException::class);
        TokenClaims::fromArray($claims);
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    private static function without(array $claims, string $key): array
    {
        unset($claims[$key]);

        return $claims;
    }
}
