// Browser smoke test of the client against the dev instance (plan Phase 4 gate, [semi]).
//
//   cd Build && npm ci && npm run smoke
//
// Each scenario drives the fixture search page in Chrome with the client active and asserts what a
// visitor would see. Writes Build/reports/smoke-phase4.md as the run log and exits non-zero on any
// failure. Uses the locally installed Chrome (CHROME_PATH, default /usr/bin/google-chrome).

import { writeFileSync, mkdirSync } from 'node:fs';
import puppeteer from 'puppeteer-core';

const base = process.env.LATCH_SEARCH_URL ?? 'https://latch.ddev.site/search';
const origin = new URL(base).origin;
const reportPath = new URL('../reports/smoke.md', import.meta.url);

const browser = await puppeteer.launch({
    executablePath: process.env.CHROME_PATH ?? '/usr/bin/google-chrome',
    args: ['--ignore-certificate-errors', '--no-sandbox'],
});

const results = [];

/**
 * @param {string} name
 * @param {(page: import('puppeteer-core').Page) => Promise<string>} run
 * @param {number[]} expectedStatuses HTTP error statuses the scenario provokes on purpose
 */
async function scenario(name, run, expectedStatuses = []) {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('response', (response) => {
        const url = new URL(response.url());
        if (response.status() >= 400 && url.pathname !== '/favicon.ico' && !expectedStatuses.includes(response.status())) {
            errors.push(`${response.status()} ${url.pathname}${url.search}`);
        }
    });
    const started = Date.now();
    try {
        await page.goto(base, { waitUntil: 'networkidle0' });
        await page.waitForFunction(() => document.documentElement.classList.contains('latch-js'));
        const detail = await run(page);
        if (errors.length > 0) {
            throw new Error('Browser errors: ' + errors.join(' | '));
        }
        results.push({ name, ok: true, detail, ms: Date.now() - started });
    } catch (error) {
        results.push({ name, ok: false, detail: String(error.message ?? error), ms: Date.now() - started });
    } finally {
        await page.close();
    }
}

const count = (page) => page.evaluate(() => {
    const text = document.querySelector('[data-latch-announce]')?.textContent ?? '';
    const match = text.match(/Found (\d+) results?/);
    return match ? Number(match[1]) : (text.includes('Found 1 result') ? 1 : null);
});

const navigations = (page) => {
    let n = 0;
    page.on('framenavigated', (frame) => {
        if (frame === page.mainFrame()) {
            n++;
        }
    });
    return () => n;
};

/** Waits until the result summary no longer reads `before` (a swap happened). */
const swapped = (page, before) => page.waitForFunction(
    (previous) => (document.querySelector('[data-latch-announce]')?.textContent ?? '') !== previous
        && document.querySelector('[data-latch-region="results"]')?.getAttribute('aria-busy') !== 'true',
    { timeout: 10000 },
    before,
);

const summary = (page) => page.evaluate(() => document.querySelector('[data-latch-announce]')?.textContent ?? '');

function assert(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

await scenario('facet click swaps the results without a page load', async (page) => {
    const navigated = navigations(page);
    const before = await count(page);
    const text = await summary(page);
    await page.click('details[data-latch-facet-panel="language"] > summary');
    await page.click('form[data-latch-facet="language"] input[value="language:fr"]');
    await swapped(page, text);
    const after = await count(page);
    const live = await page.evaluate(() => document.querySelector('[data-latch-live]')?.textContent ?? '');
    assert(navigated() === 0, 'page navigated');
    assert(after !== null && after < before, `count ${before} → ${after}`);
    assert(live.includes(String(after)), `live region says "${live}"`);
    return `${before} → ${after} results, no navigation, live region: "${live.trim()}"`;
});

await scenario('two fast clicks in two facets keep both filters', async (page) => {
    const text = await summary(page);
    await page.click('details[data-latch-facet-panel="language"] > summary');
    await page.click('details[data-latch-facet-panel="categories"] > summary');
    const category = await page.$eval('form[data-latch-facet="categories"] input[type="checkbox"]', (i) => i.value);
    // No waiting between the clicks: the second form was rendered before the first response.
    await page.click('form[data-latch-facet="language"] input[value="language:en"]');
    await page.click(`form[data-latch-facet="categories"] input[value="${category}"]`);
    await swapped(page, text);
    await page.waitForFunction(() => document.querySelector('[data-latch-region="results"]')?.getAttribute('aria-busy') !== 'true');
    await new Promise((resolve) => setTimeout(resolve, 500));
    const chips = await page.$$eval('form[data-latch-remove]', (forms) => forms.map((f) => f.dataset.latchRemove));
    assert(chips.includes('language:en') && chips.includes(category), `active filters: ${chips.join(', ')}`);
    return `active filters after both clicks: ${chips.join(', ')}`;
});

await scenario('pagination moves to page 2 and focuses the results', async (page) => {
    const text = await summary(page);
    await page.click('form[data-latch-pagination] button[value="2"]');
    await swapped(page, text);
    const start = await page.$eval('ol.results-list', (ol) => ol.getAttribute('start'));
    const focused = await page.evaluate(() => document.activeElement?.getAttribute('data-latch-region'));
    assert(start === '11', `list starts at ${start}`);
    assert(focused === 'results', `focus on ${focused}`);
    return `list starts at ${start}, focus on the results region`;
});

await scenario('per page switches to 25 on change', async (page) => {
    const text = await summary(page);
    await page.select('form[data-latch-perpage] select', '25');
    await swapped(page, text);
    const shown = await page.$$eval('ol.results-list > li', (items) => items.length);
    assert(shown === 25, `${shown} results shown`);
    return `${shown} results shown`;
});

await scenario('numeric range applies with its button', async (page) => {
    const before = await count(page);
    const text = await summary(page);
    await page.click('details[data-latch-facet-panel="authorBirthYear"] > summary');
    await page.$eval('form[data-latch-facet="authorBirthYear"] input[name="latch_range_from"]', (i) => { i.value = '1800'; });
    await page.$eval('form[data-latch-facet="authorBirthYear"] input[name="latch_range_to"]', (i) => { i.value = '1850'; });
    await page.click('form[data-latch-facet="authorBirthYear"] button[type="submit"]');
    await swapped(page, text);
    const after = await count(page);
    assert(after !== null && after < before, `count ${before} → ${after}`);
    return `${before} → ${after} results for 1800–1850`;
});

await scenario('suggest offers terms and searches the picked one', async (page) => {
    const input = 'form[data-latch-search] input[data-latch-suggest]';
    await page.click(input);
    await page.type(input, 'hist');
    await page.waitForSelector('.latch-suggest-list:not([hidden]) [role="option"]', { timeout: 5000 });
    const options = await page.$$eval('.latch-suggest-list [role="option"]', (items) => items.map((i) => i.textContent));
    const expanded = await page.$eval(input, (i) => i.getAttribute('aria-expanded'));
    const text = await summary(page);
    await page.keyboard.press('ArrowDown');
    const activeDescendant = await page.$eval(input, (i) => i.getAttribute('aria-activedescendant'));
    await page.keyboard.press('Enter');
    await swapped(page, text);
    const searched = await page.$eval(input, (i) => i.value);
    assert(expanded === 'true' && activeDescendant, 'combobox state not set');
    assert(options.includes(searched), `searched "${searched}", offered ${options.join(', ')}`);
    return `offered ${options.slice(0, 4).join(', ')}…; picked "${searched}" by keyboard`;
});

await scenario('a failed request falls back to a plain form submission', async (page) => {
    await page.setRequestInterception(true);
    page.on('request', (request) => {
        if (request.method() === 'POST' && request.headers()['x-latch-action'] === 'search-html') {
            void request.respond({ status: 503, contentType: 'text/plain', body: 'busy' });
        } else {
            void request.continue();
        }
    });
    await page.click('details[data-latch-facet-panel="language"] > summary');
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle0' }),
        page.click('form[data-latch-facet="language"] input[value="language:fr"]'),
    ]);
    const chip = await page.$('form[data-latch-remove="language:fr"]');
    assert(chip !== null, 'the native submission did not apply the filter');
    return 'client gave up, the native POST rendered the filtered page';
}, [503]);

await scenario('back navigation restores the filtered state', async (page) => {
    const text = await summary(page);
    await page.click('details[data-latch-facet-panel="language"] > summary');
    await page.click('form[data-latch-facet="language"] input[value="language:fr"]');
    await swapped(page, text);
    const filtered = await count(page);
    await page.goto(origin + '/', { waitUntil: 'networkidle0' });
    await page.goBack({ waitUntil: 'networkidle0' });
    await page.waitForFunction((expected) => {
        const t = document.querySelector('[data-latch-announce]')?.textContent ?? '';
        return t.includes(`Found ${expected} result`);
    }, { timeout: 10000 }, filtered);
    return `back on the search page with ${filtered} results`;
});

await scenario('link to this search shows a permalink that opens the same state', async (page) => {
    const text = await summary(page);
    await page.click('details[data-latch-facet-panel="language"] > summary');
    await page.click('form[data-latch-facet="language"] input[value="language:fr"]');
    await swapped(page, text);
    const filtered = await count(page);
    await page.click('form[data-latch-share] button[type="submit"]');
    await page.waitForSelector('[data-latch-share-result]:not([hidden])', { timeout: 5000 });
    const url = await page.$eval('[data-latch-share-url]', (i) => i.value);
    // `<readable slug>-<key>`, the key 6 to 12 characters (PermalinkMinter::KEY_LENGTHS).
    assert(/[?&]latch_p=(?:[0-9a-z-]+-)?[0-9a-z]{6,12}&/.test(url) && url.includes('cHash='), `permalink ${url}`);
    await page.goto(url, { waitUntil: 'networkidle0' });
    const opened = await count(page);
    assert(opened === filtered, `permalink shows ${opened}, state had ${filtered}`);
    return `${url.replace(origin, '')} opens ${opened} results`;
});

await browser.close();

const failed = results.filter((r) => !r.ok);
const lines = [
    '# Browser smoke test — client',
    '',
    `Run ${new Date().toISOString()} against \`${base}\` (dev instance, Gutenberg fixture) in Chrome via puppeteer-core. ${results.length - failed.length}/${results.length} scenarios passed.`,
    '',
    '| Scenario | Result | Detail | ms |',
    '|---|---|---|---|',
    ...results.map((r) => `| ${r.name} | ${r.ok ? 'pass' : '**FAIL**'} | ${r.detail.replace(/\|/g, '\\|')} | ${r.ms} |`),
    '',
];
mkdirSync(new URL('../reports/', import.meta.url), { recursive: true });
writeFileSync(reportPath, lines.join('\n'));
console.log(lines.join('\n'));
process.exit(failed.length > 0 ? 1 : 0);
