<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Configuration;

use F7Media\SolrStatefulSearch\Configuration\SearchSettings;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;

final class SearchSettingsTest extends TestCase
{
    use RequestFactoryTrait;

    #[Test]
    public function guardIsOffByDefault(): void
    {
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $this->searchSettingsSetup()));

        self::assertFalse($settings->guardEnabled);
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function guardBooleanCastProvider(): array
    {
        return [
            "'1' enables" => ['1', true],
            "'0' disables" => ['0', false],
            'empty string disables' => ['', false],
            "'abc' casts via (int) to 0, disables" => ['abc', false],
            'integer 1 enables' => [1, true],
            'true enables' => [true, true],
        ];
    }

    #[Test]
    #[DataProvider('guardBooleanCastProvider')]
    public function guardFollowsBoolIntCastSemantics(mixed $configured, bool $expected): void
    {
        $setup = $this->searchSettingsSetup(['legacyArguments.' => ['guard' => $configured]]);
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $setup));

        self::assertSame($expected, $settings->guardEnabled);
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function redirectStatusProvider(): array
    {
        return [
            'status 301' => [301, 301],
            'status 302' => [302, 302],
            'status 303' => [303, 303],
            'status 307' => [307, 307],
            'status 308' => [308, 308],
            'not whitelisted falls back to 302' => [418, 302],
            'non-numeric falls back to 302' => ['redirect', 302],
            'missing falls back to 302' => [null, 302],
        ];
    }

    #[Test]
    #[DataProvider('redirectStatusProvider')]
    public function redirectStatusIsWhitelisted(mixed $configured, int $expected): void
    {
        $overrides = $configured === null ? [] : ['legacyArguments.' => ['redirectStatus' => $configured]];
        $setup = $this->searchSettingsSetup($overrides);
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $setup));

        self::assertSame($expected, $settings->redirectStatus);
    }

    /**
     * @return array<string, array{0: mixed, 1: string, 2: string|null}>
     */
    public static function freeTextModeProvider(): array
    {
        return [
            'suggest' => ['suggest', SearchSettings::FREE_TEXT_SUGGEST, null],
            'open explicit' => ['open', SearchSettings::FREE_TEXT_OPEN, null],
            'missing defaults to open' => [null, SearchSettings::FREE_TEXT_OPEN, null],
            'empty is the default' => ['', SearchSettings::FREE_TEXT_OPEN, null],
            'typo fails closed' => ['sugest', SearchSettings::FREE_TEXT_SUGGEST, 'sugest'],
            'wrong case fails closed' => ['Open', SearchSettings::FREE_TEXT_SUGGEST, 'Open'],
            'a number fails closed' => [1, SearchSettings::FREE_TEXT_SUGGEST, '1'],
        ];
    }

    /**
     * `open` is the default and the only word that opens the gate; any
     * other value is a typo and must not silently remove the gate a site configured.
     */
    #[Test]
    #[DataProvider('freeTextModeProvider')]
    public function freeTextModeOpensOnlyByDefaultOrExplicitly(mixed $configured, string $expected, ?string $invalid): void
    {
        $overrides = $configured === null ? [] : ['freeText.' => ['mode' => $configured]];
        $setup = $this->searchSettingsSetup($overrides);
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $setup));

        self::assertSame($expected, $settings->freeTextMode);
        self::assertSame($invalid, $settings->invalidFreeTextMode);
    }

    /**
     * A page the page cache serves without a USER_INT carries TypoScript
     * without a computed setup, and `getSetupArray()` throws on it. Such a page has no results
     * plugin, so it is no search page: defaults, not a 500.
     */
    #[Test]
    public function typoScriptWithoutComputedSetupReadsAsAllDefaults(): void
    {
        $uncomputed = new FrontendTypoScript(new RootNode(), [], [], []);
        self::assertFalse($uncomputed->hasSetup());

        $settings = SearchSettings::fromRequest($this->routedRequest()->withAttribute('frontend.typoscript', $uncomputed));

        self::assertFalse($settings->guardEnabled);
        self::assertSame(SearchSettings::FREE_TEXT_OPEN, $settings->freeTextMode);
        self::assertFalse($settings->permalinksEnabled);
    }

    #[Test]
    public function missingFrontendTypoScriptReadsAsAllDefaults(): void
    {
        $settings = SearchSettings::fromRequest($this->bareRequest());

        self::assertFalse($settings->guardEnabled);
        self::assertSame(302, $settings->redirectStatus);
        self::assertSame(SearchSettings::FREE_TEXT_OPEN, $settings->freeTextMode);
        self::assertFalse($settings->permalinksEnabled);
        self::assertSame(SearchSettings::SLUG_SPEAKING, $settings->permalinkSlug);
        self::assertSame([], $settings->permalinkSlugFacets);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function permalinkSlugProvider(): array
    {
        return [
            'absent is speaking' => [null, SearchSettings::SLUG_SPEAKING],
            'speaking' => ['speaking', SearchSettings::SLUG_SPEAKING],
            'hash' => ['hash', SearchSettings::SLUG_HASH],
            'unknown value is speaking' => ['random', SearchSettings::SLUG_SPEAKING],
            'a number is speaking' => [1, SearchSettings::SLUG_SPEAKING],
        ];
    }

    #[Test]
    #[DataProvider('permalinkSlugProvider')]
    public function permalinkSlugIsSpeakingUnlessHash(mixed $configured, string $expected): void
    {
        $permalinks = $configured === null ? [] : ['slug' => $configured];
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $this->searchSettingsSetup(['permalinks.' => $permalinks])));

        self::assertSame($expected, $settings->permalinkSlug);
    }

    #[Test]
    public function permalinkSlugFacetsIsATrimmedListNextToTheSlugValue(): void
    {
        $setup = $this->searchSettingsSetup(['permalinks.' => ['slug' => 'speaking', 'slug.' => ['facets' => ' category, year ,, author ']]]);
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $setup));

        self::assertSame(['category', 'year', 'author'], $settings->permalinkSlugFacets);
        self::assertSame([], SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $this->searchSettingsSetup(['permalinks.' => ['slug.' => ['facets' => '']]])))->permalinkSlugFacets);
    }

    #[Test]
    public function clientBudgetIsOffWithSixtyPerSixtyByDefault(): void
    {
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $this->searchSettingsSetup()));

        self::assertFalse($settings->clientBudgetEnabled);
        self::assertSame(60, $settings->clientBudgetLimit);
        self::assertSame(60, $settings->clientBudgetInterval);
    }

    #[Test]
    public function clientBudgetReadsTheConfiguredValues(): void
    {
        $setup = $this->searchSettingsSetup(['clientBudget.' => ['enabled' => '1', 'limit' => '5', 'interval' => '120']]);
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $setup));

        self::assertTrue($settings->clientBudgetEnabled);
        self::assertSame(5, $settings->clientBudgetLimit);
        self::assertSame(120, $settings->clientBudgetInterval);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidBudgetNumberProvider(): array
    {
        return [
            'non-numeric' => ['many'],
            'zero' => ['0'],
            'negative' => ['-5'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('invalidBudgetNumberProvider')]
    public function invalidClientBudgetNumbersFallBackToSixty(mixed $configured): void
    {
        $setup = $this->searchSettingsSetup(['clientBudget.' => ['enabled' => '1', 'limit' => $configured, 'interval' => $configured]]);
        $settings = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $setup));

        self::assertSame(60, $settings->clientBudgetLimit);
        self::assertSame(60, $settings->clientBudgetInterval);
    }

    #[Test]
    public function freeTextNoindexIsOffByDefaultAndOnForOne(): void
    {
        $default = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $this->searchSettingsSetup()));
        $on = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $this->searchSettingsSetup(['freeText.' => ['noindex' => '1']])));
        $off = SearchSettings::fromRequest($this->routedRequest(typoScriptSetup: $this->searchSettingsSetup(['freeText.' => ['noindex' => '0']])));

        self::assertFalse($default->freeTextNoindex);
        self::assertTrue($on->freeTextNoindex);
        self::assertFalse($off->freeTextNoindex);
    }
}
