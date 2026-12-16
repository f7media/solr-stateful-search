<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Middleware;

use F7Media\SolrStatefulSearch\Middleware\RangeArgumentNormalizerMiddleware;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RecordingRequestHandler;
use F7Media\SolrStatefulSearch\Tests\Unit\Support\RequestFactoryTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RangeArgumentNormalizerMiddlewareTest extends TestCase
{
    use RequestFactoryTrait;

    private RangeArgumentNormalizerMiddleware $subject;

    protected function setUp(): void
    {
        $this->subject = new RangeArgumentNormalizerMiddleware();
    }

    #[Test]
    public function getRequestsPassThroughUntouched(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'GET');

        $this->subject->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
    }

    #[Test]
    public function nonArrayBodyPassesThrough(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST')->withParsedBody(null);

        $this->subject->process($request, $handler);

        self::assertTrue($handler->wasCalled());
        self::assertNull($handler->lastRequest()?->getParsedBody());
    }

    #[Test]
    public function noRangeFacetFieldPassesThrough(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: ['tx_solr' => ['q' => 'x']]);

        $this->subject->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
    }

    #[Test]
    public function bothFieldsEmptyAddsNoFilter(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'year',
            'latch_range_from' => '',
            'latch_range_to' => '',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertArrayNotHasKey('tx_solr', $body);
    }

    #[Test]
    public function fullRangeIsComposed(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'year',
            'latch_range_from' => '2000',
            'latch_range_to' => '2020',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame(['year:2000-2020'], $body['tx_solr']['filter']);
    }

    #[Test]
    public function reversedRangeIsSwapped(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'year',
            'latch_range_from' => '2020',
            'latch_range_to' => '2000',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame(['year:2000-2020'], $body['tx_solr']['filter']);
    }

    #[Test]
    public function halfOpenRangeIsClosedWithTheIndexMinimum(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'year',
            'latch_range_from' => '',
            'latch_range_to' => '2020',
            'latch_range_min' => '1900',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame(['year:1900-2020'], $body['tx_solr']['filter']);
    }

    #[Test]
    public function halfOpenRangeIsClosedWithTheIndexMaximum(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'year',
            'latch_range_from' => '2000',
            'latch_range_to' => '',
            'latch_range_max' => '2030',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame(['year:2000-2030'], $body['tx_solr']['filter']);
    }

    #[Test]
    public function halfOpenRangeWithoutAnIndexBoundAddsNoFilter(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'year',
            'latch_range_from' => '2000',
            'latch_range_to' => '',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertArrayNotHasKey('tx_solr', $body);
    }

    #[Test]
    public function existingFiltersArePreserved(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'tx_solr' => ['filter' => ['author:Smith']],
            'latch_range_facet' => 'year',
            'latch_range_from' => '2000',
            'latch_range_to' => '2020',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame(['author:Smith', 'year:2000-2020'], $body['tx_solr']['filter']);
    }

    #[Test]
    public function scientificNotationValueIsAccepted(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'year',
            'latch_range_from' => '1e3',
            'latch_range_to' => '2000',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        // PHP's numeric-string cast resolves scientific notation: (int)'1e3' === 1000.
        self::assertSame(['year:1000-2000'], $body['tx_solr']['filter']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function boundsBeyondSolrsIntRange(): array
    {
        return [
            'scientific notation far beyond' => ['1', '1000000000000000000000000000000', 'year:1-2147483647'],
            'one past PHP_INT_MAX' => ['0', '9223372036854775808', 'year:0-2147483647'],
            'one below PHP_INT_MIN' => ['-9223372036854775809', '0', 'year:-2147483648-0'],
            'exponent notation' => ['1', '1e30', 'year:1-2147483647'],
            'index bound beyond the range' => ['1800', '', 'year:1800-2147483647'],
        ];
    }

    /**
     * A bound past PHP_INT_MAX cast to an unspecified value, Solr answered
     * 400 and the vendor threw. The clamp keeps the filter one Solr can parse; a bound beyond the
     * field's range matches the same documents as the range's edge.
     */
    #[Test]
    #[DataProvider('boundsBeyondSolrsIntRange')]
    public function boundsAreClampedToSolrsIntRange(string $from, string $to, string $expected): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'year',
            'latch_range_from' => $from,
            'latch_range_to' => $to,
            'latch_range_min' => '-751',
            'latch_range_max' => '99999999999999999999',
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        self::assertSame([$expected], $body['tx_solr']['filter']);
    }

    #[Test]
    public function emptyFacetFieldPassesThrough(): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => '   ',
            'latch_range_from' => '2000',
            'latch_range_to' => '2020',
        ]);

        $this->subject->process($request, $handler);

        self::assertSame($request, $handler->lastRequest());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string|null}>
     */
    public static function dateRanges(): array
    {
        return [
            'full range' => ['2020-01-01', '2020-12-31', 'issued:202001010000-202012312359'],
            'reversed range is read as intended' => ['2020-12-31', '2020-01-01', 'issued:202001010000-202012312359'],
            'open end' => ['2020-01-01', '', 'issued:202001010000-'],
            'open start' => ['', '2020-12-31', 'issued:-202012312359'],
            'both empty adds nothing' => ['', '', null],
            'impossible date is dropped' => ['2020-02-30', '', null],
            'wrong format is dropped' => ['01.01.2020', '', null],
            'injection attempt is dropped' => ['2020-01-01-x', '', null],
        ];
    }

    #[Test]
    #[DataProvider('dateRanges')]
    public function dateRangeIsComposedInEXTSolrsDateGrammar(string $from, string $to, ?string $expected): void
    {
        $handler = new RecordingRequestHandler();
        $request = $this->routedRequest(method: 'POST', parsedBody: [
            'latch_range_facet' => 'issued',
            'latch_range_kind' => 'date',
            'latch_range_from' => $from,
            'latch_range_to' => $to,
        ]);

        $this->subject->process($request, $handler);

        $body = $handler->lastRequest()?->getParsedBody();
        self::assertIsArray($body);
        if ($expected === null) {
            self::assertArrayNotHasKey('tx_solr', $body);
        } else {
            self::assertSame([$expected], $body['tx_solr']['filter']);
        }
    }
}
