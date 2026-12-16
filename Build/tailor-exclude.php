<?php

declare(strict_types=1);

/**
 * What the TER artefact leaves out, on top of tailor's defaults (see
 * vendor/typo3/tailor/conf/ExcludeFromPackaging.php, merged here). Used via the environment
 * variable TYPO3_EXCLUDE_FROM_PACKAGING by `Build/gate.sh package`.
 *
 * The local dev instance lives in the repository root (config/, var/), and so do planning notes
 * and session state; none of it belongs in a release. The gate check additionally asserts an
 * allowlist of top-level entries, so a new local directory cannot slip into the archive, and a list
 * of required ones, so an over-eager pattern cannot drop part of the extension.
 *
 * Tailor matches directory entries as case-insensitive regular expressions anchored only at the
 * start of the relative path (`/^<entry>/i`): a bare `config` would also exclude `Configuration/`.
 * Entries here therefore end in `(\/|$)` — the slash escaped, because tailor's pattern delimiter is
 * `/` and an unescaped one breaks the pattern, which then excludes nothing.
 */
$defaults = require dirname(__DIR__) . '/.Build/vendor/typo3/tailor/conf/ExcludeFromPackaging.php';

return [
    'directories' => [...$defaults['directories'], 'config(\/|$)', 'var(\/|$)', 'planning(\/|$)', 'node_modules(\/|$)'],
    'files' => [...$defaults['files'], 'HANDOFF.md', '.editorconfig', '.gitattributes', '.php-cs-fixer.dist.php'],
];
