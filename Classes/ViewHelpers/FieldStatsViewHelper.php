<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\ViewHelpers;

use F7Media\SolrStatefulSearch\Search\FieldStatsService;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Min/max of a numeric Solr field, for the range-facet widget.
 *
 *   <f:variable name="stats" value="{latch:fieldStats(field: facet.field)}"/>
 *   ... {stats.min} ... {stats.max}
 *
 * Goes through the configured Solr connection rather than building a Solr URL (credentials
 * included) by hand, and is scoped to the plugin being rendered (its FlexForm filters, the site,
 * the visitor's access groups). The field name comes from the facet (`facet.field`), never
 * hardcoded.
 */
final class FieldStatsViewHelper extends AbstractViewHelper
{
    use RequestAwareTrait;

    protected $escapeOutput = false;

    public function __construct(
        private readonly FieldStatsService $fieldStatsService,
    ) {
    }

    public function initializeArguments(): void
    {
        $this->registerArgument('field', 'string', 'Solr field name, e.g. year_intS', true);
    }

    /**
     * @return array{min: float, max: float}
     */
    #[\Override]
    public function render(): array
    {
        $request = $this->resolveRequest();

        if (!$request instanceof ServerRequestInterface) {
            return ['min' => 0.0, 'max' => 0.0];
        }

        return $this->fieldStatsService->forField($request, $this->pluginIdFromRequest($request), (string)$this->arguments['field']);
    }
}
