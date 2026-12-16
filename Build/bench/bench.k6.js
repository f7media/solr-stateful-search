import http from 'k6/http';
import exec from 'k6/execution';
import { check } from 'k6';
import { Counter } from 'k6/metrics';
import { scraperStates } from './scraper.mjs';

// One cell of the benchmark. Env:
//   TARGET  search page URL
//   MODE    vanilla (GET with tx_solr filters), extension (state POST), bypass (state POST with a
//           field the result cache does not key, so it renders like vanilla on the same site),
//           scraper (state POST like extension, with a PATTERN)
//   MIX     A (the first 20 states, cycled uniformly) or B (500 states drawn Zipf, s = 1)
//   STATES  path of the state pool (states.mjs), mounted into the container
//   PATTERN instead of MIX, a scraper pattern (scraper.mjs): novel (always-new states from one
//           client), spread (the same stream over CLIENTS addresses, sent as X-Forwarded-For
//           10.77.<i>.1), empty (invented values, no hits). Vanilla takes it too, as GET.
//   FACETS  path of the site's value lists (states.mjs … facets), for PATTERN
//   OFFSET  first state index of the run, so the measured run never repeats the warm-up's states
//   HOST    when set, TARGET is the web container (http://ddev-latch-web/…) and k6 acts as the
//           TLS-terminating proxy in front of it: Host, X-Forwarded-Proto: https, and for spread
//           the client's X-Forwarded-For, which TYPO3 trusts through reverseProxyIP
//   RATE    requests per second (constant arrival rate), DURATION
const TARGET = __ENV.TARGET;
const MODE = __ENV.MODE;
const MIX = __ENV.MIX;
const PATTERN = __ENV.PATTERN || '';
const CLIENTS = parseInt(__ENV.CLIENTS || '1', 10);
const OFFSET = parseInt(__ENV.OFFSET || '0', 10);
const HOST = __ENV.HOST || '';
const ORIGIN = HOST ? `https://${HOST}` : TARGET.replace(/^(https?:\/\/[^/]+).*$/, '$1');
const PROXY = HOST ? { Host: HOST, 'X-Forwarded-Proto': 'https' } : {};
const scraper = PATTERN ? scraperStates(JSON.parse(open(__ENV.FACETS))) : null;
const states = PATTERN ? [] : JSON.parse(open(__ENV.STATES));
const pool = MIX === 'A' ? states.slice(0, 20) : states.slice(0, 500);

// Zipf(s = 1) over the pool: rank r is drawn with weight 1/r.
const weights = pool.map((_, i) => 1 / (i + 1));
const total = weights.reduce((a, b) => a + b, 0);
const cumulative = [];
weights.reduce((sum, w, i) => (cumulative[i] = sum + w / total), 0);

const hit = new Counter('cache_hit');
const miss = new Counter('cache_miss');
const bypass = new Counter('cache_bypass');
const none = new Counter('cache_none');
const rejected = new Counter('rejected_429');

export const options = {
    scenarios: {
        load: {
            executor: 'constant-arrival-rate',
            rate: parseInt(__ENV.RATE || '10', 10),
            timeUnit: '1s',
            duration: __ENV.DURATION || '2m',
            preAllocatedVUs: 20,
            maxVUs: 100,
        },
    },
    insecureSkipTLSVerify: true,
    summaryTrendStats: ['avg', 'med', 'p(95)', 'p(99)', 'max'],
};

// The plugin id every form of the page posts, read from the page once.
function fetchPlugin() {
    const page = http.get(TARGET, { headers: PROXY });
    const match = page.body.match(/name="latch_plugin" value="(\d+)"/);
    if (!match) {
        throw new Error('no latch_plugin on ' + TARGET);
    }
    return match[1];
}

export function setup() {
    return { plugin: MODE === 'vanilla' ? '' : fetchPlugin() };
}

function pick() {
    if (MIX === 'A') {
        return pool[(__ITER + __VU) % pool.length];
    }
    const x = Math.random();
    const i = cumulative.findIndex((c) => c >= x);
    return pool[i < 0 ? pool.length - 1 : i];
}

// One index per request across all VUs: it picks the state and, for spread, the client address.
function patternState(n) {
    return PATTERN === 'empty' ? scraper.empty(n) : scraper.novel(n);
}

function post(plugin, filters, headers) {
    let body = `latch_plugin=${plugin}`
        + filters.map((f) => `&tx_solr%5Bfilter%5D%5B%5D=${encodeURIComponent(f)}`).join('');
    if (MODE === 'bypass') {
        body += '&bench_bypass=1';
    }
    const params = { headers: { 'Content-Type': 'application/x-www-form-urlencoded', Origin: ORIGIN, ...headers } };
    // No redirects for the patterns: an unexpected redirect must stay visible.
    if (PATTERN) {
        params.redirects = 0;
    }
    return http.post(TARGET, body, params);
}

export default function (data) {
    const n = OFFSET + exec.scenario.iterationInTest;
    const filters = PATTERN ? patternState(n) : pick();
    const headers = PATTERN === 'spread' ? { ...PROXY, 'X-Forwarded-For': `10.77.${n % CLIENTS}.1` } : PROXY;
    let res;
    if (MODE === 'vanilla') {
        const query = filters.map((f, i) => `tx_solr%5Bfilter%5D%5B${i}%5D=${encodeURIComponent(f)}`).join('&');
        res = http.get(`${TARGET}?${query}`, { headers });
    } else {
        res = post(data.plugin, filters, headers);
    }
    const cache = res.headers['X-Latch-Cache'];
    (cache === 'hit' ? hit : cache === 'miss' ? miss : cache === 'bypass' ? bypass : none).add(1);
    if (res.status === 429) {
        rejected.add(1);
    }
    // A limiter's 429 is an answer, not a failure: rejected_429 counts it.
    check(res, { 'status 200': (r) => r.status === 200 || (PATTERN !== '' && r.status === 429) });
}
