<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Permalink;

use F7Media\SolrStatefulSearch\Exception\PermalinkStateException;

/**
 * The key of a permalink and the slug grammar it ends: one class owns deriving a key and parsing
 * it back, so the URL handed out and the URL the resolver reads cannot disagree.
 *
 * A key is {@see LENGTHS}[0] characters derived from the state hash ({@see derive()}), so the same
 * state always gets the same key — at the same moment, a month later, or after the garbage
 * collection removed and a visitor re-minted it. When a prefix is taken by another state, the
 * minter extends the key to the next length; every extension is a prefix of the next, so it stays
 * a function of the state. 36^6 is about 2.2 × 10^9.
 *
 * Lowercase base36: TYPO3's default collation compares case-insensitively, so a mixed-case
 * alphabet would promise more distinct keys than the UNIQUE column keeps apart.
 *
 * A slug is `<text>-<key>` or the key alone. The text is hyphen-joined `[a-z0-9]` runs
 * ({@see PermalinkTextBuilder}); the key is the last run. A text whose last run happens to look
 * like a key is harmless: an unknown key redirects to the plain page like any other broken link.
 *
 * @internal
 */
final class PermalinkKey
{
    /** Key lengths the minter tries in turn. */
    public const array LENGTHS = [6, 8, 10, 12];

    private const string ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyz';

    /**
     * The first $length characters of the state hash's key: one base36 character per hash byte.
     * A byte modulo 36 is very slightly biased towards `0`–`3`, which costs nothing here — the key
     * is an identifier, not a secret, and the UNIQUE column catches every collision.
     *
     * @param string $stateHash A sha256 hex digest.
     */
    public static function derive(string $stateHash, int $length): string
    {
        $bytes = (string)hex2bin($stateHash);
        if (strlen($bytes) < $length) {
            throw new PermalinkStateException('A permalink key needs a sha256 hash', 1790238502);
        }

        $key = '';
        for ($i = 0; $i < $length; $i++) {
            $key .= self::ALPHABET[ord($bytes[$i]) % 36];
        }

        return $key;
    }

    /**
     * Splits a `latch_p` value into its text and key; null when it is not a slug at all.
     *
     * @return array{text: string, key: string}|null
     */
    public static function parseSlug(string $slug): ?array
    {
        if (preg_match(self::slugPattern(), $slug, $matches) !== 1) {
            return null;
        }

        return ['text' => $matches['text'], 'key' => $matches['key']];
    }

    private static function slugPattern(): string
    {
        $keys = implode('|', array_map(static fn (int $length): string => '[a-z0-9]{' . $length . '}', self::LENGTHS));

        return '/^(?:(?<text>[a-z0-9]+(?:-[a-z0-9]+)*)-)?(?<key>' . $keys . ')$/';
    }
}
