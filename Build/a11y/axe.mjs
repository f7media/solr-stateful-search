// Runs axe-core against the fixture search pages of the dev instance and writes a report.
//
//   cd Build && npm ci && npm run a11y
//
// Pages: the initial render, a filtered state (one facet in use, so its panel renders open), the
// same with every facet disclosure opened (options inside closed panels are checked too), and the
// suggest combobox open with an option highlighted. The client is active in all of them.
// Exits non-zero on any violation, whatever its impact: the fixture pages have a site layout
// (main landmark, h1), so every finding is the extension's own. Uses the locally
// installed Chrome (CHROME_PATH, default /usr/bin/google-chrome) instead of downloading one.

import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import puppeteer from 'puppeteer-core';

const require = createRequire(import.meta.url);
const axeSource = readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');
const base = process.env.LATCH_SEARCH_URL ?? 'https://latch.ddev.site/search';
const reportPath = new URL('../reports/axe.md', import.meta.url);

const browser = await puppeteer.launch({
    executablePath: process.env.CHROME_PATH ?? '/usr/bin/google-chrome',
    args: ['--ignore-certificate-errors', '--no-sandbox'],
});

async function audit(label, prepare) {
    const page = await browser.newPage();
    await page.goto(base, { waitUntil: 'networkidle0' });
    await prepare(page);
    await page.addScriptTag({ content: axeSource });
    const result = await page.evaluate(async () => window.axe.run(document, {
        runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'best-practice'] },
    }));
    await page.close();
    return { label, result };
}

const runs = [];
runs.push(await audit('initial render', async () => {}));
runs.push(await audit('filtered (language facet in use)', async (page) => {
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle0' }),
        page.evaluate(() => {
            const form = document.querySelector('form[data-latch-facet="language"]');
            form.querySelector('input[type="checkbox"]').checked = true;
            form.submit();
        }),
    ]);
}));
runs.push(await audit('all disclosures open', async (page) => {
    await page.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
}));
runs.push(await audit('suggest list open, option highlighted (client active)', async (page) => {
    const input = 'form[data-latch-search] input[data-latch-suggest]';
    await page.waitForFunction(() => document.documentElement.classList.contains('latch-js'));
    await page.click(input);
    await page.type(input, 'hist');
    await page.waitForSelector('.latch-suggest-list:not([hidden]) [role="option"]', { timeout: 5000 });
    await page.keyboard.press('ArrowDown');
}));

await browser.close();

let failing = 0;
const lines = [
    '# axe-core report — search page rendering and client',
    '',
    `Generated ${new Date().toISOString()} against \`${base}\` (dev instance, Gutenberg fixture), axe-core ${JSON.parse(readFileSync(require.resolve('axe-core/package.json'), 'utf8')).version}, rules: WCAG 2.1 A/AA + best practice. The extension's client is active (\`html.latch-js\`).`,
    '',
    'The fixture pages have a minimal site layout (a `<main>` landmark with the page title as `<h1>`), so every finding below is the extension\'s own markup. The gate fails on any violation.',
    '',
];
for (const { label, result } of runs) {
    failing += result.violations.length;
    lines.push(`## ${label}`, '', `Violations: ${result.violations.length}; passes: ${result.passes.length}; incomplete: ${result.incomplete.length}.`, '');
    for (const v of result.violations) {
        lines.push(`- **${v.impact}** \`${v.id}\` — ${v.help} (${v.nodes.length} node${v.nodes.length === 1 ? '' : 's'})`);
        for (const node of v.nodes.slice(0, 3)) {
            lines.push(`  - \`${node.target.join(' ')}\``);
        }
    }
    lines.push('');
}
mkdirSync(new URL('../reports/', import.meta.url), { recursive: true });
writeFileSync(reportPath, lines.join('\n'));
console.log(lines.join('\n'));
process.exit(failing > 0 ? 1 : 0);
