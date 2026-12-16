<?php

declare(strict_types=1);

/**
 * TYPO3's extension scanner on the command line (plan Phase 6 gate).
 *
 * The core ships the scanner only as an Install Tool action. This runs the same pipeline the
 * action runs per file — PHP parser, name resolution, the core's matchers with their configuration
 * — over this extension's PHP code. The matcher list is read from the Install Tool controller
 * (or, in newer 14.3 releases, the matcher registry), so the check follows the installed TYPO3
 * version.
 *
 * Exits non-zero on a **strong** match (the scanner is certain). **Weak** matches are name-based
 * guesses without type information — the Install Tool shows them as "possibly affected" — and
 * are listed for review, not failed on. Reviewed 2026-09-24 (17 weak matches), all false
 * positives, each a name shared with removed API on an unrelated class:
 *
 *   ->type             this extension's StateTokenPayload (not TypoScriptFrontendController::$type)
 *   ->uid              this extension's Permalink (not ReplaceFileController)
 *   error()            SymfonyStyle and this extension's own response helpers (not TypoScriptParser)
 *   addStyleSheet()    AssetCollector (not DocumentTemplate)
 *   ->data             ContentObjectRenderer, current API
 *   getSession()       FrontendUserAuthentication, current API (not Extbase persistence)
 *   getLanguageId()    SiteLanguage, current API (not the section-markup events)
 *
 * A new weak match is a prompt to look, not a failure; update this list when one is reviewed.
 *
 *   ddev exec php Build/scripts/extension-scan.php
 */

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Install\Controller\UpgradeController;
use TYPO3\CMS\Install\ExtensionScanner\Php\MatcherFactory;
use TYPO3\CMS\Install\ExtensionScanner\Php\MatcherRegistry;

$root = dirname(__DIR__, 2);
$classLoader = require $root . '/.Build/vendor/autoload.php';
SystemEnvironmentBuilder::run(0, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
Bootstrap::init($classLoader);

// The scanner is internal to EXT:install and moved within 14.3: newer patch releases keep the
// matcher list in a registry and the two helper visitors in a namespace of their own.
if (class_exists(MatcherRegistry::class)) {
    $matcherConfiguration = (new MatcherRegistry())->getMatcherConfigurations();
    $visitors = 'TYPO3\\CMS\\Install\\ExtensionScanner\\Php\\Visitor\\';
} else {
    $matcherConfiguration = (new ReflectionClass(UpgradeController::class))->getDefaultProperties()['matchers'];
    $visitors = 'TYPO3\\CMS\\Install\\ExtensionScanner\\Php\\';
}
$generatorClassesResolver = $visitors . 'GeneratorClassesResolver';
$codeStatistics = $visitors . 'CodeStatistics';
$parser = (new ParserFactory())->createForVersion(PhpVersion::fromComponents(8, 4));

$files = [];
foreach (['Classes', 'Configuration'] as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}
$files = [...$files, ...glob($root . '/ext_*.php')];
sort($files);

$strong = 0;
$weak = 0;
foreach ($files as $path) {
    $statements = (new NodeTraverser(new NameResolver()))->traverse($parser->parse((string)file_get_contents($path)) ?? []);

    $traverser = new NodeTraverser();
    $traverser->addVisitor(new $generatorClassesResolver());
    $traverser->addVisitor(new $codeStatistics());
    $matchers = (new MatcherFactory())->createAll($matcherConfiguration);
    foreach ($matchers as $matcher) {
        $traverser->addVisitor($matcher);
    }
    $traverser->traverse($statements);

    foreach ($matchers as $matcher) {
        foreach ($matcher->getMatches() as $match) {
            $match['indicator'] === 'strong' ? $strong++ : $weak++;
            printf(
                "%s:%d [%s] %s (%s)\n",
                substr($path, strlen($root) + 1),
                $match['line'],
                $match['indicator'],
                $match['message'],
                implode(', ', $match['restFiles'] ?? []),
            );
        }
    }
}

printf("Extension scanner: %d file(s), %d strong, %d weak (listed for review).\n", count($files), $strong, $weak);
exit($strong === 0 ? 0 : 1);
