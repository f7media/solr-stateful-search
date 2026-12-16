<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Security;

use F7Media\SolrStatefulSearch\Exception\TokenInvalidException;
use F7Media\SolrStatefulSearch\Security\TokenType;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\SecurityFixturesTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Forged tokens built by hand against the wire format. White-box on purpose: the HKDF info
 * strings are part of the wire format, and a change to them must show up as a failing test.
 */
final class TokenForgeryTest extends TestCase
{
    use SecurityFixturesTrait;

    private const string KEY = 'unit-test-encryption-key-0123456789';

    #[Test]
    public function aRetiredTokenTypeIsRejectedEvenUnderTheRightKeys(): void
    {
        // A `state` token minted by an earlier version of the extension, sealed under keys that
        // still verify: the claim set is refused because the type no longer exists.
        $forged = $this->forge(['typ' => 'state'], TokenType::Suggestion);

        $this->expectException(TokenInvalidException::class);
        $this->expectExceptionCode(1790238301);

        $this->tokenService()->verify($forged, TokenType::Suggestion);
    }

    #[Test]
    public function forgeryHelperProducesTokensTheServiceAccepts(): void
    {
        // Guards the two tests above against passing because the helper itself is broken.
        $token = $this->forge(['typ' => 'suggestion', 'term' => 'history'], TokenType::Suggestion);

        self::assertSame('history', $this->tokenService()->verify($token, TokenType::Suggestion)->term);
    }

    /**
     * @param array<string, int|string> $claims Overrides on a valid claim set.
     */
    private function forge(array $claims, TokenType $keysOf): string
    {
        $claims += ['typ' => $keysOf->value, 'iat' => 1_700_000_000, 'site' => 'main', 'page' => 2, 'lang' => 0, 'term' => ''];
        $prefix = 'solr_stateful_search/' . $keysOf->value;
        $encKey = hash_hkdf('sha256', self::KEY, 32, $prefix . '/enc/v2');
        $hmacKey = hash_hkdf('sha256', self::KEY, 32, $prefix . '/hmac/v2');

        $iv = random_bytes(16);
        $ciphertext = (string)openssl_encrypt(json_encode($claims, JSON_THROW_ON_ERROR), 'AES-256-CBC', $encKey, OPENSSL_RAW_DATA, $iv);
        $mac = hash_hmac('sha256', $iv . $ciphertext, $hmacKey, true);

        return rtrim(strtr(base64_encode($iv . $ciphertext . $mac), '+/', '-_'), '=');
    }
}
