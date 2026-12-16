# Benchmark: repeated search states, vanilla EXT:solr vs this extension

Measures what a repeated search state costs: Solr `/select` requests per 100 search requests,
and response time, on the ddev dev instance (`latch`).

| Mode | Site | Request |
|---|---|---|
| `vanilla` | second site, `/second/search`, plain EXT:solr | GET with `tx_solr[filter][i]=…` |
| `bypass` | main site, `/search`, this extension | state POST plus one field the result cache does not key, so every request renders: the extension's cost without its cache, on the same data as `extension` |
| `extension` | main site, `/search`, this extension | state POST with the page's plugin field |

| Mix | States |
|---|---|
| `A` | the first 20 states of the pool, cycled uniformly: crawlers revisiting the same states |
| `B` | 500 states drawn Zipf (s = 1): a long tail with popular heads |

Each site's state pool comes from its own rendered search page (`states.mjs`): single filters on
the subject, author, bookshelf and category facets, then each combined with a language.

## Run

```bash
ddev start                                  # instance populated by Build/setup.sh
Build/bench/run.sh <vanilla|bypass|extension> <A|B> [rate=10] [duration=2m]
```

Each cell empties the result cache, warms up for 30 s at the same rate, then measures. k6 runs
in Docker (`grafana/k6`) on the ddev network at a constant arrival rate. Solr's own request
counter is read around the measured run, so the warm-up and the page fetch in `setup()` are not
counted.

`results.md` holds the last full matrix: both mixes, three modes, two runs each.

## Scraper patterns

What a *targeted scraper* costs: one that loads the page once and posts facet permutations. The design and the matrix are in
`planning/notes/bot-defense-simulation-brief.md`.

| Pattern | Requests |
|---|---|
| `novel` | one client, every request a new 2- or 3-facet combination of real values |
| `spread` | the same stream over `CLIENTS` addresses: request `n` carries `X-Forwarded-For: 10.77.<n mod CLIENTS>.1` |
| `empty` | one client, `subjects:x-<10 chars>`: an invented value, no hits |

```bash
Build/bench/run.sh scraper <novel|spread|empty> [rate=10] [duration=2m]   # this extension
Build/bench/run.sh vanilla <novel|spread|empty> [rate=10] [duration=2m]   # plain EXT:solr, GET
CLIENTS=5 Build/bench/run.sh scraper spread                                # default CLIENTS=20
```

States are a pure function of a request index (`scraper.mjs`), drawn from each site's value
lists (`facets-<site>.json`, written by `states.mjs … facets` on the first run). The warm-up
(10 s) starts at index 0, the measured run at 100 000, and the result cache is emptied between
them, so no state repeats within a cell and every cache row afterwards is the measured run's.
`node dryrun.mjs facets-extension.json` proves it (exits non-zero on a repeat). The plugin id
comes from the page once. A `429` is counted (`r429`), not failed.

**Route.** The pattern cells (vanilla included) go to the web container directly,
`http://ddev-latch-web` with `Host: latch.ddev.site`, not through ddev's router: traefik replaces
a client's `X-Forwarded-For` with the address it sees, so `spread` would collapse into one client.
k6 then plays the TLS-terminating proxy a production site has in front: it sends
`X-Forwarded-Proto: https`, and for `spread` the client's `X-Forwarded-For`. latch trusts the ddev
network for that (`SYS/reverseProxyIP` = the `ddev_default` subnet,
`reverseProxyHeaderMultiValue = first`, set by `Build/setup.sh`; dev instance only). Without
`X-Forwarded-For` (`novel`, `empty`) the client is k6's container address. Verified 2026-10-28
with budget 60 for 20 s at 10 req/s: N = 20 → no 429, N = 1 → 141 of 202 answered 429. The mixes
`A`/`B` still go through the router (TLS), as in `results.md`; pattern numbers carry no TLS cost.

**The limiter** is the Hardening chapter's `SearchBudgetListener`, copied into the dev fixture
(`Build/fixture/latch_fixture`, cache `latch_search_budget`). It is off unless a budget is set:
`BUDGET=60 run.sh scraper spread` writes `60 60` (budget, window in seconds; `WINDOW` sets the
second) to `var/latch-budget` after the warm-up and removes it after the measured run, also on
abort. The listener reads that file per request, so switching it needs no container restart; an
environment variable would not work, because `ddev exec` only sets it for its own process. The
listener's counters are emptied before every measured run. `LATCH_BUDGET` in the web server's
environment would override the file (the functional test uses that).

`run.sh scraper gc [rate] [duration]` measures the caching framework's garbage collection, as the
scheduler task the Hardening chapter recommends would run it: a novel run writes rows, the cell
waits until the last of them has expired (rows live 300 s), a 60 s run writes fresh rows, then
`latch:fixture:cache-gc` runs. The first run's rows should go and the fresh ones stay. GC right
after a pattern cell would remove nothing, because no row has expired yet; the first night's
`rows_after_gc` showed exactly that and was dropped.

## The matrix (night run)

```bash
Build/bench/matrix.sh [core|all]          # all = core passes 1 and 2, then the appendix
python3 Build/bench/report.py > Build/bench/out/scraper/report.md
Build/bench/matrix.sh load                # the gc cell and saturation at 60/90/120 req/s
python3 Build/bench/report.py Build/bench/out/scraper-load > Build/bench/out/scraper-load/report.md
```

`load` is the second night: the gc cell (3 min of rows, the wait, 60 s fresh; about 10 min), then
vanilla and extension at 60, 90 and 120 req/s of new states, 2 min each; about 35 min in all.
It writes to `out/scraper-load/`. A cell that cannot keep the rate counts `dropped_iterations`
(k6 runs out of its 100 VUs).

`matrix.sh` holds the cells of the brief as data: nine core cells (rate 10, `DURATION` 3m), pass 2
in reverse order, then the appendix (budget 20 and 120 × N 5 and 20; saturation at 30 req/s for
2 min, vanilla and extension); about 1 h 35 min with 30 s pauses (`PAUSE`), estimate printed at
start. It is resumable: a cell whose `out/scraper/<id>.json` exists is skipped, so the same command
continues after an abort. Every result line goes to `out/scraper/matrix.log` with a timestamp, a
cell's stderr to `<id>.err`; a failing cell is logged and the run goes on, exiting non-zero at the
end. The run holds the machine awake (`systemd-inhibit --what=sleep:idle`). `ONLY=<regex>` limits
the cells and `OUT=<dir>` writes elsewhere under `out/`, for trials that must not mark the real
run's cells as done. `report.py [dir]` prints Markdown tables and the machine line, numbers only.

Each cell writes `out/<name>.json` last (name: `NAME`, default `<mode>-<pattern>`), with
`requests`, `solr_selects_per_100`, `p50_ms`, `p95_ms`, `hit_ratio`, `r429`, `rows` and `bytes`
of the result cache table after the run, `dropped_iterations`, `p99_ms`, and the mean container CPU (`docker stats`, one sample
about every 10 s; 100 % = one core).
