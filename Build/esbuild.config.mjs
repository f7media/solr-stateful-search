// Builds the shipped assets from Build/src into Resources/Public.
//
//   npm run build
//
// Deterministic: no timestamps, no source maps, no legal comments, fixed target — the gate
// rebuilds in CI and fails on any difference to the committed files.

import { build } from 'esbuild';

const common = {
    bundle: true,
    minify: true,
    legalComments: 'none',
    target: ['es2022', 'chrome111', 'firefox121', 'safari16.4'],
    logLevel: 'warning',
};

await build({
    ...common,
    entryPoints: ['src/js/index.js'],
    format: 'esm',
    outfile: '../Resources/Public/JavaScript/solr-stateful-search.js',
});

await build({
    ...common,
    entryPoints: ['src/css/index.css'],
    outfile: '../Resources/Public/Css/solr-stateful-search.css',
});
