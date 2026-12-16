<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Permalink;

use F7Media\SolrStatefulSearch\Permalink\PermalinkKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The key of a permalink is a function of the state hash, every longer key extends the shorter
 * one, and the slug grammar parses `<text>-<key>` and a bare key.
 */
final class PermalinkKeyTest extends TestCase
{
    #[Test]
    public function theKeyIsAFunctionOfTheHashAndOfTheAlphabet(): void
    {
        $hash = hash('sha256', 'state');

        self::assertSame(PermalinkKey::derive($hash, 6), PermalinkKey::derive($hash, 6));
        self::assertMatchesRegularExpression('/^[0-9a-z]{6}$/', PermalinkKey::derive($hash, 6));
        self::assertNotSame(PermalinkKey::derive($hash, 6), PermalinkKey::derive(hash('sha256', 'other'), 6));
    }

    #[Test]
    public function everyLongerKeyExtendsTheShorterOne(): void
    {
        $hash = hash('sha256', 'state');
        $previous = '';

        foreach (PermalinkKey::LENGTHS as $length) {
            $key = PermalinkKey::derive($hash, $length);

            self::assertSame($length, strlen($key));
            self::assertTrue(str_starts_with($key, $previous), $key . ' does not extend ' . $previous);
            $previous = $key;
        }
    }

    /**
     * @return array<string, array{0: string, 1: array{text: string, key: string}|null}>
     */
    public static function slugs(): array
    {
        return [
            'text and key' => ['typo3-blog-2025-k3x9qa', ['text' => 'typo3-blog-2025', 'key' => 'k3x9qa']],
            'bare key' => ['k3x9qa', ['text' => '', 'key' => 'k3x9qa']],
            'extended key' => ['fr-k3x9qa7b', ['text' => 'fr', 'key' => 'k3x9qa7b']],
            'longest key' => ['4f9k2m1qz7bt', ['text' => '', 'key' => '4f9k2m1qz7bt']],
            'key of no derived length' => ['fr-k3x9qa7', null],
            'last run too short for a key' => ['typo3-blog-2025', null],
            'last run that looks like a key' => ['typo3-blog-202500', ['text' => 'typo3-blog', 'key' => '202500']],
            'uppercase' => ['Typo3-K3X9QA', null],
            'double hyphen' => ['typo3--k3x9qa', null],
            'leading hyphen' => ['-k3x9qa', null],
            'trailing hyphen' => ['k3x9qa-', null],
            'too long a key' => ['k3x9qak3x9qak', null],
            'empty' => ['', null],
        ];
    }

    /**
     * @param array{text: string, key: string}|null $expected
     */
    #[Test]
    #[DataProvider('slugs')]
    public function theSlugGrammarSplitsTextAndKey(string $slug, ?array $expected): void
    {
        self::assertSame($expected, PermalinkKey::parseSlug($slug));
    }
}
