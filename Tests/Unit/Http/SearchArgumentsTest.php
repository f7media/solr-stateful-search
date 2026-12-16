<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Http;

use F7Media\SolrStatefulSearch\Http\Protocol;
use F7Media\SolrStatefulSearch\Http\SearchArguments;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\ServerRequest;

final class SearchArgumentsTest extends TestCase
{
    use RequestFactoryTrait;

    #[Test]
    public function queryArgumentsAreReadFromTheQueryString(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(query: ['tx_solr' => ['q' => 'foo']]));

        self::assertSame(['q' => 'foo'], $arguments->queryArguments);
        self::assertTrue($arguments->hasQueryArguments());
        self::assertNull($arguments->bodyArguments);
    }

    #[Test]
    public function bodyArgumentsAreReadFromTheParsedBody(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'foo']],
        ));

        self::assertSame(['q' => 'foo'], $arguments->bodyArguments);
        self::assertNull($arguments->queryArguments);
        self::assertFalse($arguments->hasQueryArguments());
    }

    #[Test]
    public function nonArrayTxSolrInTheQueryIsIgnored(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(query: ['tx_solr' => 'not-an-array']));

        self::assertNull($arguments->queryArguments);
        self::assertFalse($arguments->hasQueryArguments());
    }

    #[Test]
    public function nonArrayTxSolrInTheBodyIsIgnored(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => 'not-an-array'],
        ));

        self::assertNull($arguments->bodyArguments);
        self::assertFalse($arguments->isStatePost());
    }

    #[Test]
    public function missingPageArgumentsAttributeReadsAsPageZero(): void
    {
        $request = $this->routedRequest()->withoutAttribute('routing');
        $arguments = SearchArguments::fromRequest($request);

        self::assertSame(0, $arguments->pageId);
        self::assertSame('0', $arguments->pageType);
    }

    #[Test]
    public function isStatePostOnlyForPostWithABody(): void
    {
        $post = SearchArguments::fromRequest($this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => ['q' => 'foo']]));
        self::assertTrue($post->isStatePost());

        $postNoBody = SearchArguments::fromRequest($this->routedRequest(method: 'POST'));
        self::assertFalse($postNoBody->isStatePost());

        $get = SearchArguments::fromRequest($this->routedRequest(method: 'GET', query: ['tx_solr' => ['q' => 'foo']]));
        self::assertFalse($get->isStatePost());

        $getWithPluginField = SearchArguments::fromRequest($this->routedRequest(method: 'GET', query: [Protocol::PLUGIN_FIELD => '12']));
        self::assertFalse($getWithPluginField->isStatePost());
    }

    #[Test]
    public function suggestionTokenIsReadFromTheBody(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(
            method: 'POST',
            parsedBody: ['tx_solr' => ['q' => 'foo'], 'latch_suggestion' => 'suggestion-token'],
        ));

        self::assertSame('suggestion-token', $arguments->suggestionToken);
    }

    #[Test]
    public function missingSuggestionTokenReadsAsEmptyString(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => ['q' => 'foo']]));

        self::assertSame('', $arguments->suggestionToken);
    }

    #[Test]
    public function absentPluginFieldReadsAsNull(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => ['q' => 'foo']]));

        self::assertNull($arguments->postedPluginId);
    }

    #[Test]
    public function positiveIntegerPluginFieldIsRead(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(method: 'POST', parsedBody: [Protocol::PLUGIN_FIELD => '12']));

        self::assertSame(12, $arguments->postedPluginId);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidPluginFieldProvider(): array
    {
        return [
            'text' => ['abc'],
            'negative' => ['-1'],
            'zero' => ['0'],
            'leading zero' => ['012'],
            'too long' => ['12345678901'],
            'array' => [['12']],
            'empty string' => [''],
        ];
    }

    #[Test]
    #[DataProvider('invalidPluginFieldProvider')]
    public function invalidPluginFieldReadsAsZero(mixed $value): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(method: 'POST', parsedBody: [Protocol::PLUGIN_FIELD => $value]));

        self::assertSame(0, $arguments->postedPluginId);
    }

    #[Test]
    public function routingFactsComeFromTheRequestAttributes(): void
    {
        $arguments = SearchArguments::fromRequest($this->routedRequest(siteIdentifier: 'main', pageId: 42, pageType: '7384', languageId: 2));

        self::assertSame('main', $arguments->siteIdentifier);
        self::assertSame(42, $arguments->pageId);
        self::assertSame('7384', $arguments->pageType);
        self::assertSame(2, $arguments->languageId);
    }

    #[Test]
    public function noRoutingAttributesReadAsEmptyDefaults(): void
    {
        $arguments = SearchArguments::fromRequest(new ServerRequest('https://example.test/'));

        self::assertSame('', $arguments->siteIdentifier);
        self::assertSame(0, $arguments->pageId);
        self::assertSame('0', $arguments->pageType);
        self::assertSame(0, $arguments->languageId);
        self::assertFalse($arguments->isPost);
    }

    /**
     * A plugin-field-only POST ("remove all filters", a range form) is a state POST.
     */
    #[Test]
    public function pluginFieldOnlyPostIsAStatePost(): void
    {
        $arguments = SearchArguments::fromRequest(
            $this->routedRequest(method: 'POST', parsedBody: [Protocol::PLUGIN_FIELD => '12']),
        );

        self::assertTrue($arguments->isStatePost());
        self::assertNull($arguments->bodyArguments);
    }

    /**
     * A body field outside the protocol is another plugin's input and must
     * be visible as such, so the result cache can refuse the request.
     */
    #[Test]
    public function bodyFieldsOutsideTheProtocolAreListed(): void
    {
        $own = [
            Protocol::NAMESPACE => ['q' => 'x'],
            Protocol::PLUGIN_FIELD => '12',
            Protocol::RANGE_FACET_FIELD => 'year',
            Protocol::RANGE_FROM_FIELD => '1',
            Protocol::RANGE_TO_FIELD => '2',
            Protocol::ACTION_FIELD => 'permalink',
        ];

        self::assertSame([], SearchArguments::fromRequest($this->routedRequest(method: 'POST', parsedBody: $own))->foreignBodyFields);
        self::assertSame(
            ['tx_other', '0'],
            SearchArguments::fromRequest($this->routedRequest(method: 'POST', parsedBody: $own + ['tx_other' => ['x' => 'y'], 0 => 'numeric']))->foreignBodyFields,
        );
        self::assertSame([], SearchArguments::fromRequest($this->routedRequest(query: ['tx_solr' => ['q' => 'x']]))->foreignBodyFields);
    }
}
