// Builds the state pool for one site from its own rendered search page: single filters on the
// option facets, then each of them combined with a language, in page order. Prints JSON:
// a list of states, each a list of `facet:value` filters.
//
//   node states.mjs <search page URL> <vanilla|extension> > states.json
//   node states.mjs <search page URL> <vanilla|extension> facets > facets.json
//
// With `facets`, prints the value lists instead, `{facet: [values]}` for the option facets and
// the language: what the scraper patterns combine (scraper.mjs).
const [, , url, kind, output = 'states'] = process.argv;


const html = await (await fetch(url)).text();
const values = kind === 'vanilla'
    ? [...html.matchAll(/tx_solr%5Bfilter%5D%5B0%5D=([^"&]+)/g)].map((m) => decodeURIComponent(m[1].replaceAll('+', ' ')))
    : [...html.matchAll(/name="tx_solr\[filter\]\[\]" value="([^"]+)"/g)].map((m) => m[1].replaceAll('&amp;', '&').replaceAll('&quot;', '"'));

const unique = [...new Set(values)];
const singles = unique.filter((v) => /^(subjects|author|bookshelves|categories):/.test(v));
const languages = unique.filter((v) => v.startsWith('language:'));

if (output === 'facets') {
    const facets = {};
    for (const v of [...singles, ...languages]) {
        const name = v.slice(0, v.indexOf(':'));
        (facets[name] ??= []).push(v.slice(name.length + 1));
    }
    process.stdout.write(JSON.stringify(facets));
    process.exit(0);
}

const states = singles.map((v) => [v]);
for (const language of languages) {
    for (const v of singles) {
        states.push([v, language]);
    }
}
process.stdout.write(JSON.stringify(states));
