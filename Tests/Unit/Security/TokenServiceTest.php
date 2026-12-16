<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Security;

use F7Media\SolrStatefulSearch\Exception\TokenExpiredException;
use F7Media\SolrStatefulSearch\Exception\TokenInvalidException;
use F7Media\SolrStatefulSearch\Security\TokenType;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\SecurityFixturesTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TokenServiceTest extends TestCase
{
    use SecurityFixturesTrait;

    #[Test]
    public function suggestionTokenRoundTrips(): void
    {
        $service = $this->tokenService();

        $token = $service->issueSuggestion('vintage', 'main', 12, 0);
        $payload = $service->verify($token, TokenType::Suggestion);

        self::assertSame('vintage', $payload->term);
        self::assertSame('main', $payload->siteIdentifier);
        self::assertSame(12, $payload->pageId);
        self::assertSame(0, $payload->languageId);
    }

    #[Test]
    public function tamperingWithTheIvIsRejected(): void
    {
        $service = $this->tokenService();
        $token = $service->issueSuggestion('vintage', 'main', 12, 1);

        $tampered = $this->flipByte($token, 0);

        $this->expectException(TokenInvalidException::class);
        $service->verify($tampered, TokenType::Suggestion);
    }

    #[Test]
    public function tamperingWithTheCiphertextIsRejected(): void
    {
        $service = $this->tokenService();
        $token = $service->issueSuggestion('vintage', 'main', 12, 1);

        // Byte 20 sits inside the ciphertext for any payload this call produces (IV is 16 bytes).
        $tampered = $this->flipByte($token, 20);

        $this->expectException(TokenInvalidException::class);
        $service->verify($tampered, TokenType::Suggestion);
    }

    #[Test]
    public function tamperingWithTheMacIsRejected(): void
    {
        $service = $this->tokenService();
        $token = $service->issueSuggestion('vintage', 'main', 12, 1);

        $raw = $this->rawBytes($token);
        $tampered = $this->flipByte($token, strlen($raw) - 1);

        $this->expectException(TokenInvalidException::class);
        $service->verify($tampered, TokenType::Suggestion);
    }

    #[Test]
    public function truncatedTokenIsRejected(): void
    {
        $service = $this->tokenService();
        $token = $service->issueSuggestion('vintage', 'main', 12, 1);

        $this->expectException(TokenInvalidException::class);
        $service->verify(substr($token, 0, 10), TokenType::Suggestion);
    }

    #[Test]
    public function tokenFromAnotherKeyIsRejected(): void
    {
        $issuer = $this->tokenService(encryptionKeyProvider: $this->encryptionKeyProvider('key-a-0123456789abcdef0123456789'));
        $verifier = $this->tokenService(encryptionKeyProvider: $this->encryptionKeyProvider('key-b-0123456789abcdef0123456789'));

        $token = $issuer->issueSuggestion('vintage', 'main', 12, 1);

        $this->expectException(TokenInvalidException::class);
        $verifier->verify($token, TokenType::Suggestion);
    }

    /**
     * The standard base64 alphabet (`+`, `/`, `=`) is rejected outright by the strict
     * urlsafe-only decoder, before HMAC verification is even attempted.
     */
    #[Test]
    public function standardBase64VariantIsRejected(): void
    {
        $service = $this->tokenService();
        $token = $service->issueSuggestion('vintage', 'main', 12, 1);

        // The standard-alphabet re-encoding of the exact same bytes: translate the urlsafe
        // substitutions back and restore padding, which the urlsafe wire format never carries.
        $standardVariant = strtr($token, '-_', '+/') . '==';

        $this->expectException(TokenInvalidException::class);
        $service->verify($standardVariant, TokenType::Suggestion);
    }

    #[Test]
    public function expiredTokenThrowsAndCarriesThePayload(): void
    {
        $clock = $this->clock(1_700_000_000);
        $service = $this->tokenService($clock);

        $token = $service->issueSuggestion('vintage', 'main', 12, 1);
        $clock->modify('+1801 seconds');

        try {
            $service->verify($token, TokenType::Suggestion);
            self::fail('Expected TokenExpiredException');
        } catch (TokenExpiredException $expired) {
            self::assertNotNull($expired->claims);
            self::assertSame('main', $expired->claims->siteIdentifier);
            self::assertSame(12, $expired->claims->pageId);
        }
    }

    #[Test]
    public function tokenIsAcceptedExactlyAtTheTtlBoundary(): void
    {
        $clock = $this->clock(1_700_000_000);
        $service = $this->tokenService($clock);

        $token = $service->issueSuggestion('vintage', 'main', 12, 1);
        $clock->modify('+1800 seconds');

        $payload = $service->verify($token, TokenType::Suggestion);
        self::assertSame(12, $payload->pageId);
    }

    #[Test]
    public function tokenExpiresOneSecondPastTheTtl(): void
    {
        $clock = $this->clock(1_700_000_000);
        $service = $this->tokenService($clock);

        $token = $service->issueSuggestion('vintage', 'main', 12, 1);
        $clock->modify('+1801 seconds');

        $this->expectException(TokenExpiredException::class);
        $service->verify($token, TokenType::Suggestion);
    }

    #[Test]
    public function tokenIssuedWithinTheClockSkewIsAccepted(): void
    {
        $clock = $this->clock(1_700_000_000);
        $service = $this->tokenService($clock);

        $clock->modify('+59 seconds');
        $token = $service->issueSuggestion('vintage', 'main', 12, 1);
        $clock->modify('-59 seconds');

        $payload = $service->verify($token, TokenType::Suggestion);
        self::assertSame(12, $payload->pageId);
    }

    #[Test]
    public function tokenIssuedBeyondTheClockSkewIsRejected(): void
    {
        $clock = $this->clock(1_700_000_000);
        $service = $this->tokenService($clock);

        $clock->modify('+61 seconds');
        $token = $service->issueSuggestion('vintage', 'main', 12, 1);
        $clock->modify('-61 seconds');

        $this->expectException(TokenInvalidException::class);
        $service->verify($token, TokenType::Suggestion);
    }

    #[Test]
    public function invalidUtf8TermDoesNotThrowOnIssue(): void
    {
        $service = $this->tokenService();

        $token = $service->issueSuggestion("broken \xB1\x31 term", 'main', 12, 0);

        self::assertNotSame('', $token);

        $payload = $service->verify($token, TokenType::Suggestion);
        self::assertStringContainsString('broken', $payload->term);
    }

    private function rawBytes(string $token): string
    {
        $padded = str_pad(strtr($token, '-_', '+/'), (int)(ceil(strlen($token) / 4) * 4), '=');

        return (string)base64_decode($padded, true);
    }

    private function flipByte(string $token, int $offset): string
    {
        $raw = $this->rawBytes($token);
        $raw[$offset] = chr(ord($raw[$offset]) ^ 0xFF);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
