<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Security;

use F7Media\SolrStatefulSearch\Exception\ConfigurationException;
use F7Media\SolrStatefulSearch\Exception\TokenExpiredException;
use F7Media\SolrStatefulSearch\Exception\TokenInvalidException;
use JsonException;
use Psr\Clock\ClockInterface;

/**
 * Issues and verifies AES-256-CBC + HMAC-SHA256 encrypted tokens.
 *
 * Wire format: base64url( iv[16] + ciphertext + hmac[32] ), unpadded. Payload: {@see TokenClaims}.
 *
 * Encrypt-then-MAC: the HMAC covers iv+ciphertext, is computed before returning and verified
 * before decryption, so tampering is rejected without any decryption oracle.
 *
 * Keys are derived from `SYS.encryptionKey` via HKDF-SHA256 with an info string per
 * {@see TokenType}, and the `typ` claim inside is checked on top. The info strings are wire-format
 * identifiers: changing one invalidates every token in flight, so they are versioned, not renamed.
 *
 * @internal
 */
final class TokenService
{
    private const string CIPHER = 'AES-256-CBC';

    private const int IV_LENGTH = 16;

    private const string HMAC_ALGO = 'sha256';

    private const int HMAC_LENGTH = 32;

    /**
     * Tolerated clock skew for `iat`. Tokens are minted and verified by the same installation,
     * but on several web nodes whose clocks may drift; beyond this a future `iat` means the token
     * was forged with a stolen key or the clock is broken, and both are refusals.
     */
    private const int MAX_CLOCK_SKEW_SECONDS = 60;

    /** How long a suggestion stays submittable after the suggester offered it. */
    public const int TTL_SECONDS = 1800;

    /**
     * @var array<string, array{0: string, 1: string}> Encryption and HMAC key per token type.
     */
    private array $keys = [];

    public function __construct(
        private readonly EncryptionKeyProviderInterface $encryptionKeyProvider,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Mints a token for a single suggestion the server itself produced.
     *
     * Bound to site and language, not page: the suggester answers on whatever page the search
     * box sits on (often a header box on every page), while the term is submitted to the search
     * page. The page claim records where it was minted, for diagnostics only.
     */
    public function issueSuggestion(string $term, string $siteIdentifier, int $pageId, int $languageId): string
    {
        return $this->seal(new TokenClaims(
            TokenType::Suggestion,
            $this->now(),
            $siteIdentifier,
            $pageId,
            $languageId,
            $term,
        ));
    }

    /**
     * @throws TokenExpiredException Token is authentic but older than the TTL.
     * @throws TokenInvalidException Token is malformed, tampered with, of another type, or from the future.
     */
    public function verify(string $token, TokenType $expectedType): TokenClaims
    {
        $raw = $this->base64urlDecode($token);

        if ($raw === null) {
            throw new TokenInvalidException('Token is not valid base64url', 1790238310);
        }

        // Minimum valid length: IV(16) + one cipher block + HMAC(32).
        if (strlen($raw) < self::IV_LENGTH + 16 + self::HMAC_LENGTH) {
            throw new TokenInvalidException('Token is truncated', 1790238311);
        }

        [$encKey, $hmacKey] = $this->keys($expectedType);

        $hmacOffset = strlen($raw) - self::HMAC_LENGTH;
        $iv = substr($raw, 0, self::IV_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH, $hmacOffset - self::IV_LENGTH);
        $storedMac = substr($raw, $hmacOffset);

        // Verify the HMAC before touching the ciphertext — rejects tampering with no
        // decryption oracle. hash_equals is constant-time. A token of another type fails here,
        // because its MAC was computed under that type's key.
        $expectedMac = hash_hmac(self::HMAC_ALGO, $iv . $ciphertext, $hmacKey, true);
        if (!hash_equals($expectedMac, $storedMac)) {
            throw new TokenInvalidException('HMAC verification failed', 1790238312);
        }

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $encKey, OPENSSL_RAW_DATA, $iv);

        if ($plaintext === false) {
            throw new TokenInvalidException('Decryption failed', 1790238313);
        }

        try {
            $claims = json_decode($plaintext, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new TokenInvalidException('Payload is not valid JSON', 1790238314, $jsonException);
        }

        $payload = TokenClaims::fromArray(is_array($claims) ? $claims : []);

        $now = $this->now();

        if ($payload->issuedAt > $now + self::MAX_CLOCK_SKEW_SECONDS) {
            throw new TokenInvalidException('Token issued in the future', 1790238316);
        }

        $age = $now - $payload->issuedAt;
        $ttl = self::TTL_SECONDS;

        if ($age > $ttl) {
            throw new TokenExpiredException(sprintf('Token expired (age %ds, max %ds)', $age, $ttl), 1790238317, $payload);
        }

        return $payload;
    }

    private function seal(TokenClaims $payload): string
    {
        [$encKey, $hmacKey] = $this->keys($payload->type);

        // Invalid UTF-8 (a term from a broken client) is substituted rather than thrown on: the
        // token is minted inside a ViewHelper, where an exception takes the whole page down.
        $json = json_encode($payload->toArray(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);

        $iv = random_bytes(self::IV_LENGTH);
        $ciphertext = openssl_encrypt($json, self::CIPHER, $encKey, OPENSSL_RAW_DATA, $iv);

        if ($ciphertext === false) {
            throw new ConfigurationException('Encryption failed: ' . openssl_error_string(), 1790238318);
        }

        $mac = hash_hmac(self::HMAC_ALGO, $iv . $ciphertext, $hmacKey, true);

        return $this->base64urlEncode($iv . $ciphertext . $mac);
    }

    /**
     * @return array{0: string, 1: string} Encryption key, then HMAC key, for $type.
     */
    private function keys(TokenType $type): array
    {
        if (!isset($this->keys[$type->value])) {
            $ikm = $this->encryptionKeyProvider->get();
            $prefix = 'solr_stateful_search/' . $type->value;

            $this->keys[$type->value] = [
                hash_hkdf(self::HMAC_ALGO, $ikm, 32, $prefix . '/enc/v2'),
                hash_hkdf(self::HMAC_ALGO, $ikm, 32, $prefix . '/hmac/v2'),
            ];
        }

        return $this->keys[$type->value];
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Strict: only the unpadded base64url alphabet, so each token has exactly one encoding.
     */
    private function base64urlDecode(string $data): ?string
    {
        if ($data === '' || preg_match('/^[A-Za-z0-9_-]+$/', $data) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded !== false ? $decoded : null;
    }
}
