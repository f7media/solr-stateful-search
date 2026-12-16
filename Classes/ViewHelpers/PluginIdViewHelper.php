<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\ViewHelpers;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * The default-language tt_content uid of the plugin being rendered, 0 outside a plugin.
 *
 *   <div data-latch-root="{latch:pluginId()}">
 *
 * For markup that needs the plugin before any result set exists (the layout's root element);
 * inside a search the same value is `{state.pluginId}`.
 */
final class PluginIdViewHelper extends AbstractViewHelper
{
    use RequestAwareTrait;

    #[\Override]
    public function render(): int
    {
        $request = $this->resolveRequest();

        return $request instanceof ServerRequestInterface ? $this->pluginIdFromRequest($request) : 0;
    }
}
