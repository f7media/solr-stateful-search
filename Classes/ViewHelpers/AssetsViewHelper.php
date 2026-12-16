<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\ViewHelpers;

use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Registers this extension's stylesheet and script with TYPO3's AssetCollector.
 *
 *   <latch:assets/>
 *
 * Called from the layouts, so the assets load only on pages this extension renders, never
 * site-wide. A file that is not there (a build not yet run) is skipped rather than registered as a
 * broken reference. Both are registered with fixed identifiers, so a site can replace either one by
 * registering its own file under the same identifier first, or drop it with
 * `AssetCollector::removeStyleSheet()` / `removeJavaScript()`.
 */
final class AssetsViewHelper extends AbstractViewHelper
{
    /** Identifier of both the stylesheet and the script in the AssetCollector. */
    public const string ASSET_IDENTIFIER = 'solr-stateful-search';

    public const string STYLESHEET = 'EXT:solr_stateful_search/Resources/Public/Css/solr-stateful-search.css';

    public const string SCRIPT = 'EXT:solr_stateful_search/Resources/Public/JavaScript/solr-stateful-search.js';

    public function __construct(
        private readonly AssetCollector $assetCollector,
    ) {
    }

    #[\Override]
    public function render(): string
    {
        if ($this->exists(self::STYLESHEET) && !$this->assetCollector->hasStyleSheet(self::ASSET_IDENTIFIER)) {
            $this->assetCollector->addStyleSheet(self::ASSET_IDENTIFIER, self::STYLESHEET);
        }

        if ($this->exists(self::SCRIPT) && !$this->assetCollector->hasJavaScript(self::ASSET_IDENTIFIER)) {
            $this->assetCollector->addJavaScript(self::ASSET_IDENTIFIER, self::SCRIPT, ['type' => 'module']);
        }

        return '';
    }

    private function exists(string $path): bool
    {
        $absolute = GeneralUtility::getFileAbsFileName($path);

        return $absolute !== '' && is_file($absolute);
    }
}
