// Proves that a scraper cell never repeats a state: draws the indices one cell uses (warm-up from
// 0, the measured run from OFFSET) and counts distinct canonical keys. Exits non-zero otherwise.
//
//   node dryrun.mjs facets-extension.json [draws=2000]
import { readFileSync } from 'node:fs';
import { canonicalKey, scraperStates } from './scraper.mjs';

const [, , file, draws = '2000'] = process.argv;
const { novel, empty, total } = scraperStates(JSON.parse(readFileSync(file, 'utf8')));
const count = parseInt(draws, 10);
const offset = 100000;

let failed = false;
for (const [name, draw] of [['novel', novel], ['empty', empty]]) {
    const keys = new Set();
    for (let n = 0; n < count; n++) {
        keys.add(canonicalKey(draw(n)));
        keys.add(canonicalKey(draw(offset + n)));
    }
    const ok = keys.size === 2 * count;
    failed ||= !ok;
    console.log(`${name}: ${2 * count} draws, ${keys.size} distinct${ok ? '' : '  REPEATS'}  e.g. ${JSON.stringify(draw(0))}`);
}
console.log(`novel combinations available: ${total}`);
process.exit(failed ? 1 : 0);
