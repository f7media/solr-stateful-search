<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Security;

use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\Security\RequestBinding;
use F7Media\SolrStatefulSearch\Security\TokenClaims;
use F7Media\SolrStatefulSearch\Security\TokenType;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequestBindingTest extends TestCase
{
    use RequestFactoryTrait;

    private RequestBinding $subject;

    protected function setUp(): void
    {
        $this->subject = new RequestBinding();
    }

    #[Test]
    public function boundTokenIsBound(): void
    {
        $payload = new TokenClaims(TokenType::Suggestion, 1, 'main', 12, 1, 'term');
        $arguments = $this->searchArguments(siteIdentifier: 'main', pageId: 12, languageId: 1);

        self::assertTrue($this->subject->isBoundTo($payload, $arguments));
    }

    #[Test]
    public function siteMismatchIsNotBound(): void
    {
        $payload = new TokenClaims(TokenType::Suggestion, 1, 'main', 12, 1, 'term');
        $arguments = $this->searchArguments(siteIdentifier: 'other', pageId: 12, languageId: 1);

        self::assertFalse($this->subject->isBoundTo($payload, $arguments));
    }

    #[Test]
    public function languageMismatchIsNotBound(): void
    {
        $payload = new TokenClaims(TokenType::Suggestion, 1, 'main', 12, 1, 'term');
        $arguments = $this->searchArguments(siteIdentifier: 'main', pageId: 12, languageId: 2);

        self::assertFalse($this->subject->isBoundTo($payload, $arguments));
    }

    #[Test]
    public function pageIsNotPartOfTheBinding(): void
    {
        $payload = new TokenClaims(TokenType::Suggestion, 1, 'main', 12, 1, 'term');
        $arguments = $this->searchArguments(siteIdentifier: 'main', pageId: 999, languageId: 1);

        self::assertTrue($this->subject->isBoundTo($payload, $arguments));
    }

    #[Test]
    public function siteMismatchWithAnotherPageIsNotBound(): void
    {
        $payload = new TokenClaims(TokenType::Suggestion, 1, 'main', 12, 1, 'term');
        $arguments = $this->searchArguments(siteIdentifier: 'other', pageId: 12, languageId: 1);

        self::assertFalse($this->subject->isBoundTo($payload, $arguments));
    }

    #[Test]
    public function emptyRequestSiteIsNotBound(): void
    {
        $payload = new TokenClaims(TokenType::Suggestion, 1, 'main', 12, 1, 'term');
        $arguments = $this->searchArguments(siteIdentifier: '', pageId: 12, languageId: 1);

        self::assertFalse($this->subject->isBoundTo($payload, $arguments));
    }

    private function searchArguments(string $siteIdentifier, int $pageId, int $languageId): SearchArguments
    {
        return SearchArguments::fromRequest(
            $this->routedRequest(siteIdentifier: $siteIdentifier === '' ? 'unused' : $siteIdentifier, pageId: $pageId, languageId: $languageId)
                ->withAttribute('site', $siteIdentifier === '' ? null : $this->site($siteIdentifier)),
        );
    }
}
