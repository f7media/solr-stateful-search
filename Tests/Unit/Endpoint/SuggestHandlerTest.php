<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Endpoint;

use F7Media\SolrStatefulSearch\Endpoint\SuggestHandler;
use F7Media\SolrStatefulSearch\Search\SuggestProvider;
use F7Media\SolrStatefulSearch\Security\TokenType;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\SecurityFixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\Http\StreamFactory;

final class SuggestHandlerTest extends TestCase
{
    use RequestFactoryTrait;
    use SecurityFixturesTrait;

    private SuggestProvider&MockObject $suggestProvider;

    protected function setUp(): void
    {
        $this->suggestProvider = $this->createMock(SuggestProvider::class);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function prefixesOutsideTheBounds(): array
    {
        return [
            'too short' => ['a'],
            // Each suggest call is a Solr query, so no unbounded prefix.
            'too long' => [str_repeat('a', 101)],
        ];
    }

    #[Test]
    #[DataProvider('prefixesOutsideTheBounds')]
    public function prefixOutsideTheBoundsDoesNotAskSolr(string $prefix): void
    {
        $this->suggestProvider->expects(self::never())->method('suggest');

        $response = $this->subject()->suggest($this->routedRequest(method: 'POST', parsedBody: ['q' => $prefix]));

        self::assertSame('{"suggestions":[]}', (string)$response->getBody());
    }

    #[Test]
    public function suggestionsCarrySuggestionTokensForTheirTerm(): void
    {
        $this->suggestProvider->method('suggest')->willReturn(['history']);
        $tokenService = $this->tokenService();

        $response = new SuggestHandler($this->suggestProvider, $tokenService, new ResponseFactory(), new StreamFactory())
            ->suggest($this->routedRequest(
                method: 'POST',
                parsedBody: ['q' => 'hist'],
                typoScriptSetup: $this->searchSettingsSetup(['freeText.' => ['mode' => 'suggest']]),
            ));

        $decoded = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $token = $decoded['suggestions'][0]['token'] ?? null;
        self::assertIsString($token);
        self::assertSame('history', $tokenService->verify($token, TokenType::Suggestion)->term);
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * With the free-text guard off nobody checks suggestion tokens, so none are minted.
     */
    #[Test]
    public function openModeSuggestionsCarryNoToken(): void
    {
        $this->suggestProvider->method('suggest')->willReturn(['history']);

        $response = $this->subject()->suggest($this->routedRequest(
            method: 'POST',
            parsedBody: ['q' => 'hist'],
            typoScriptSetup: $this->searchSettingsSetup(['freeText.' => ['mode' => 'open']]),
        ));

        self::assertSame('{"suggestions":[{"term":"history"}]}', (string)$response->getBody());
    }

    private function subject(): SuggestHandler
    {
        return new SuggestHandler($this->suggestProvider, $this->tokenService(), new ResponseFactory(), new StreamFactory());
    }
}
