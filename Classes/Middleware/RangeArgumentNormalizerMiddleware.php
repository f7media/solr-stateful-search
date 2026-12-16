<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Middleware;

use F7Media\SolrStatefulSearch\Http\Protocol;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Composes a range facet's `<facetName>:<from>-<to>` filter from the separate fields a form
 * without JavaScript posts.
 *
 * In: a POST with `latch_range_facet`, `latch_range_from`, `latch_range_to`, optionally the index
 * bounds `latch_range_min`/`latch_range_max` and `latch_range_kind=date`.
 *
 * Out: the same request with one more `tx_solr[filter][]` entry. An open bound is closed with the
 * index bound; bounds are clamped to Solr's `int` range. No filter when a bound cannot be closed or
 * both are empty. Runs before the legacy argument guard, which must see the finished filter set.
 *
 * @see Documentation/Developer/Architecture.rst, section "The range normalizer"
 * @internal
 */
final readonly class RangeArgumentNormalizerMiddleware implements MiddlewareInterface
{
    /** Solr's `int` field range. A bound outside it is a Solr 400, not a wider range. */
    private const int SOLR_INT_MIN = -2147483648;

    private const int SOLR_INT_MAX = 2147483647;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $body = $request->getParsedBody();

        if ($request->getMethod() !== 'POST' || !is_array($body)) {
            return $handler->handle($request);
        }

        $facetName = $this->scalar($body[Protocol::RANGE_FACET_FIELD] ?? null);

        if ($facetName === '') {
            return $handler->handle($request);
        }

        if ($this->scalar($body[Protocol::RANGE_KIND_FIELD] ?? null) === 'date') {
            $filter = $this->dateFilter($facetName, $body);

            return $handler->handle($filter === null ? $request : $request->withParsedBody($this->inject($body, $filter)));
        }

        $from = $this->integer($body[Protocol::RANGE_FROM_FIELD] ?? null);
        $to = $this->integer($body[Protocol::RANGE_TO_FIELD] ?? null);

        // Untouched range: no filter, rather than a no-op one that costs a cache entry.
        if ($from === null && $to === null) {
            return $handler->handle($request);
        }

        $from ??= $this->integer($body[Protocol::RANGE_MIN_FIELD] ?? null);
        $to ??= $this->integer($body[Protocol::RANGE_MAX_FIELD] ?? null);

        // A half-open range cannot be encoded — the decoder would throw. Drop it instead.
        if ($from === null || $to === null) {
            return $handler->handle($request);
        }

        // A reversed range is a user slip, not an attack: read it as intended.
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $filter = $facetName . ':' . $from . '-' . $to;

        return $handler->handle($request->withParsedBody($this->inject($body, $filter)));
    }

    /**
     * A date range from two `YYYY-MM-DD` fields (what `<input type="date">` submits), in EXT:solr's
     * date filter grammar `<facet>:YYYYMMDD0000-YYYYMMDD2359`.
     *
     * Unlike the numeric decoder, EXT:solr's date decoder accepts an open side (an empty bound reads
     * as `*`), so a half-open date range is kept rather than dropped. Only strictly valid calendar
     * dates are passed on: EXT:solr's decoder fails with an error on anything it cannot parse.
     *
     * @param array<array-key, mixed> $body
     */
    private function dateFilter(string $facetName, array $body): ?string
    {
        $from = $this->date($body[Protocol::RANGE_FROM_FIELD] ?? null);
        $to = $this->date($body[Protocol::RANGE_TO_FIELD] ?? null);

        if ($from === null && $to === null) {
            return null;
        }

        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return $facetName . ':' . ($from !== null ? $from . '0000' : '') . '-' . ($to !== null ? $to . '2359' : '');
    }

    /**
     * `YYYY-MM-DD` as `YYYYMMDD`, or null unless it is a real calendar date.
     */
    private function date(mixed $value): ?string
    {
        $raw = $this->scalar($value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $parts) !== 1 || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            return null;
        }

        return $parts[1] . $parts[2] . $parts[3];
    }

    /**
     * Appends the composed filter to `tx_solr[filter]`, keeping whatever the form already
     * carried for the other facets.
     *
     * @param array<array-key, mixed> $body
     * @return array<array-key, mixed>
     */
    private function inject(array $body, string $filter): array
    {
        $namespace = is_array($body[Protocol::NAMESPACE] ?? null) ? $body[Protocol::NAMESPACE] : [];
        $filters = is_array($namespace['filter'] ?? null) ? array_values($namespace['filter']) : [];

        $filters[] = $filter;

        $namespace['filter'] = $filters;
        $body[Protocol::NAMESPACE] = $namespace;

        return $body;
    }

    private function scalar(mixed $value): string
    {
        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * Null for "not supplied", so an intentional 0 stays distinguishable from an empty field —
     * `year_intS` makes 0 an unlikely bound, but the class must not depend on that.
     *
     * Clamped to {@see SOLR_INT_MIN}..{@see SOLR_INT_MAX}, through a float so that a digit string
     * past PHP_INT_MAX clamps instead of overflowing into an unspecified value. The precision a
     * float loses above 2^53 does not matter inside that range.
     */
    private function integer(mixed $value): ?int
    {
        $raw = $this->scalar($value);

        if (!is_numeric($raw)) {
            return null;
        }

        return (int)max(self::SOLR_INT_MIN, min(self::SOLR_INT_MAX, (float)$raw));
    }
}
