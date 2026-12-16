<?php

declare(strict_types=1);

/**
 * Every wire name the code exposes appears in the Reference chapter: the string constants of
 * Http\Protocol, and every `data-latch-*` attribute and `--latch-*` custom property in the
 * templates and the client sources. Exits non-zero and lists what is missing.
 *
 * Run from the repository root: `php Build/scripts/reference-check.php`.
 */

$root = dirname(__DIR__, 2);
require $root . '/.Build/vendor/autoload.php';

$reference = (string)file_get_contents($root . '/Documentation/Reference/Index.rst');

$names = [];
foreach ((new ReflectionClass(F7Media\SolrStatefulSearch\Http\Protocol::class))->getReflectionConstants() as $constant) {
    if (is_string($constant->getValue())) {
        $names[] = $constant->getValue();
    }
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/Resources/Private', FilesystemIterator::SKIP_DOTS));
$sources = [];
foreach ($files as $file) {
    if ($file->isFile() && $file->getExtension() === 'html') {
        $sources[] = $file->getPathname();
    }
}
foreach (glob($root . '/Build/src/{js,css}/*.{js,css}', GLOB_BRACE) ?: [] as $file) {
    $sources[] = $file;
}
foreach ($sources as $file) {
    preg_match_all('/(?:data-latch-[a-z-]+|--latch-[a-z-]+)/', (string)file_get_contents($file), $matches);
    array_push($names, ...$matches[0]);
}

$missing = array_values(array_filter(
    array_unique($names),
    static fn (string $name): bool => !str_contains($reference, $name),
));
sort($missing);

if ($missing !== []) {
    fwrite(STDERR, "Missing from Documentation/Reference/Index.rst:\n  " . implode("\n  ", $missing) . "\n");
    exit(1);
}

echo 'Reference chapter covers ' . count(array_unique($names)) . " wire names.\n";
