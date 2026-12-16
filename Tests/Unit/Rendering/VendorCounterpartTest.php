<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Rendering;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Guards the extension's core promise: every Fluid template/partial/layout EXT:solr 14 ships
 * (outside its Backend module, which this extension never renders) has a counterpart at this
 * extension's rootPath — so the plugin never falls through to a vendor template with a crawlable
 * `<a href>` facet link that this extension's own override forgot to write.
 *
 * Backend templates are excluded: this extension overrides only the frontend rootPath, never
 * `module.tx_solr` (`view.templateRootPaths` for the backend modules is untouched).
 */
final class VendorCounterpartTest extends TestCase
{
    #[Test]
    public function everyVendorFrontendTemplateHasACounterpart(): void
    {
        $vendorPath = InstalledVersions::getInstallPath('apache-solr-for-typo3/solr');
        self::assertIsString($vendorPath, 'apache-solr-for-typo3/solr is not installed via Composer.');

        $vendorPrivateResources = rtrim($vendorPath, '/') . '/Resources/Private';
        $ownPrivateResources = dirname(__DIR__, 3) . '/Resources/Private';

        self::assertDirectoryExists($vendorPrivateResources);

        $missing = [];

        foreach (['Templates', 'Partials', 'Layouts'] as $directory) {
            $vendorDirectory = $vendorPrivateResources . '/' . $directory;

            if (!is_dir($vendorDirectory)) {
                continue;
            }

            foreach ($this->htmlFiles($vendorDirectory) as $relativePath) {
                if ($this->isBackendPath($relativePath)) {
                    continue;
                }

                $ownFile = $ownPrivateResources . '/' . $directory . '/' . $relativePath;

                if (!is_file($ownFile)) {
                    $missing[] = $directory . '/' . $relativePath;
                }
            }
        }

        self::assertSame(
            [],
            $missing,
            "Missing counterpart(s) for vendor EXT:solr template(s) at this extension's rootPath:\n - "
                . implode("\n - ", $missing),
        );
    }

    /**
     * All `*.html` files under `$directory`, as paths relative to it, forward-slash separated.
     *
     * @return list<string>
     */
    private function htmlFiles(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $fileInfo) {
            \assert($fileInfo instanceof \SplFileInfo);

            if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'html') {
                continue;
            }

            $relative = substr($fileInfo->getPathname(), strlen($directory) + 1);
            $files[] = str_replace('\\', '/', $relative);
        }

        sort($files);

        return $files;
    }

    private function isBackendPath(string $relativePath): bool
    {
        return str_starts_with($relativePath, 'Backend/') || str_contains($relativePath, '/Backend/');
    }
}
