// Size budget for the shipped assets (plan Phase 4 gate): JS ≤ 15 KB and CSS ≤ 6 KB, minified and
// gzipped. Run after the build: `npm run size`.

import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

const budgets = [
    ['../../Resources/Public/JavaScript/solr-stateful-search.js', 15 * 1024],
    ['../../Resources/Public/Css/solr-stateful-search.css', 6 * 1024],
];

let over = false;
for (const [file, budget] of budgets) {
    const gzipped = gzipSync(readFileSync(new URL(file, import.meta.url)), { level: 9 }).length;
    const ok = gzipped <= budget;
    over ||= !ok;
    console.log(`${ok ? 'ok  ' : 'OVER'} ${file.replace('../../', '')}: ${gzipped} B gz (budget ${budget} B)`);
}
process.exit(over ? 1 : 0);
