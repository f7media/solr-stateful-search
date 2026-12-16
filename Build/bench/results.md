# Benchmark results

> **Read before quoting a number.** These series were measured before the rework that preceded 1.0.0: the forms still
> carried an origin token, and the result cache was on by default. The token cost microseconds
> and does not change the picture; the cache columns describe the extension *with the cache
> switched on*. Vanilla EXT:solr ran on 300 records and the extension on 2000, so a comparison
> between the two is a comparison of two data sets as well; only the columns within one site
> compare like with like.

Two series on 2026-10-02, ddev instance `latch` with `LATCH_LIMIT=2000`: 2000 catalogue records
on the main site (this extension), 300 on the second site (vanilla EXT:solr), one Solr core.
Laptop, Intel Core Ultra 7 155U, 14 threads, everything in Docker on the same machine. 10
requests per second for 2 minutes after a 30 s warm-up, two runs per cell. Commands:
`Build/bench/run.sh <mode> <mix> 10 2m`.

Series 2 (current code) caches the bounds of numeric range facets across requests. Series 1, at
commit `c95f4ee`, did not: every render asked Solr for them, so an uncached render cost two
queries. Vanilla was measured in series 1 only; its code did not change.

| Mix | Metric | Vanilla | Without cache | Extension | Series 1: without cache / extension |
|---|---|---|---|---|---|
| A (20 states) | Solr selects per 100 requests | 100.3 / 100.3 | 100.3 / 100.3 | 0.4 / 0.4 | 200.3 / 0.5 |
| A | p50 response time, ms | 120 / 56 | 114 / 118 | 53 / 29 | 55–117 / 26 |
| A | p95 response time, ms | 137 / 100 | 129 / 134 | 59 / 55 | 67–134 / 31 |
| A | cache hit ratio | — | — | 1.00 / 1.00 | — / 1.00 |
| B (500 states, Zipf) | Solr selects per 100 requests | 100.3 / 100.3 | 100.3 / 100.3 | 17.1 / 17.9 | 200.3 / 32–34 |
| B | p50 response time, ms | 54 / 55 | 112 / 111 | 54 / 28 | 53–56 / 28–57 |
| B | p95 response time, ms | 65 / 67 | 132 / 130 | 119 / 56 | 65–129 / 61–132 |
| B | cache hit ratio | — | — | 0.83 / 0.83 | — / 0.83–0.84 |

Values are run 1 / run 2. No request failed.

## Reading

- **Solr load is the robust number.** It did not move between runs. With repeated states the
  extension sends one Solr query per two hundred and fifty requests instead of one per request.
  With the long-tail mix, five in six requests are cache hits and Solr load falls to under a
  fifth.
- **An uncached render costs what vanilla costs: one Solr query.** In series 1 it cost two,
  because the numeric range widget asked Solr for its field's bounds on every render. Those
  bounds depend only on the scope, not on the visitor's filters, and are now cached for ten
  minutes in the suggest cache.
- **Response times are noisy on a laptop.** The same cell varied by a factor of two between runs
  and series, in both directions. Within one run a hit answers in roughly half the time of a
  render or less; the p95 of mix B is dominated by the misses.
- Vanilla runs on 300 records, the extension on 2000; the *without cache* column is the
  same-data comparison for the extension's own cost.

## Scraper (2026-10-28)

Night run of `Build/bench/matrix.sh all`, 23:15 to 00:42, 24 cells, none failed
(planning/notes/bot-defense-simulation-brief.md). Machine: 2026-10-29 · Linux 7.0.0-38-generic · Intel(R) Core(TM) Ultra 7 155U · Docker version 29.9.2, build a82e528. Same instance and data as
above (2000 records on the extension's site, 300 on the vanilla site).

Every cell sends states the cache has never seen: `novel` walks the 2- and 3-facet combinations
of the site's own facet values, `empty` invents values that match nothing, `spread` is the
`novel` stream from N client addresses. 10 requests per second for 3 minutes after a 10 s
warm-up; the result cache is emptied before each measured run. The limiter cells run the
manual's budget listener (fixture copy, 60 requests per address per 60 s unless the appendix
says otherwise). Core cells ran twice, the second pass in reverse order. The appendix ran once;
its saturation cells at 30 requests per second for 2 minutes.

These cells go to the web container directly, not through ddev's router: the router replaces a
client's `X-Forwarded-For`. They therefore carry no TLS cost, and their response times are not
comparable with the series above.

**Core, cost per request (pass 1 · pass 2 · delta)**

| Cell | Selects/100 P1 | P2 | Δ | Hits P1 | 429 P1 | P2 | p50 ms P1 | P2 | p95 ms P1 | P2 | Δ p95 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| vanilla-novel | 100.3 | 100.3 | +0.0 | 0.00 | 0 % | 0 % | 46.3 | 46.0 | 55.4 | 55.5 | +0.1 |
| vanilla-empty | 100.3 | 100.3 | +0.0 | 0.00 | 0 % | 0 % | 45.0 | 45.3 | 54.1 | 54.4 | +0.3 |
| extension-novel | 100.3 | 100.4 | +0.1 | 0.00 | 0 % | 0 % | 44.7 | 44.0 | 53.6 | 53.1 | -0.5 |
| extension-spread20 | 100.3 | 100.3 | +0.0 | 0.00 | 0 % | 0 % | 43.1 | 44.2 | 52.6 | 53.0 | +0.4 |
| extension-empty | 100.4 | 100.3 | -0.1 | 0.00 | 0 % | 0 % | 44.1 | 42.6 | 52.7 | 51.5 | -1.2 |
| limiter-novel | 13.7 | 13.7 | +0.0 | 0.00 | 87 % | 87 % | 24.2 | 24.2 | 46.8 | 46.7 | -0.1 |
| limiter-spread20 | 100.3 | 100.3 | +0.0 | 0.00 | 0 % | 0 % | 44.6 | 43.7 | 54.1 | 53.7 | -0.4 |
| limiter-spread5 | 52.8 | 52.4 | -0.4 | 0.00 | 48 % | 48 % | 34.6 | 34.2 | 52.2 | 52.7 | +0.5 |
| limiter-empty | 13.7 | 13.7 | +0.0 | 0.00 | 87 % | 87 % | 24.3 | 24.3 | 45.6 | 47.0 | +1.4 |

**Core, result cache after the run and container CPU (pass 1 · pass 2; CPU 100 % = one core)**

| Cell | Requests P1 | Rows P1 | P2 | MB P1 | Rows after GC P1 | KB / row | CPU web % P1 | P2 | CPU Solr % P1 | P2 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| vanilla-novel | 1801 | 0 | 0 | 0.0 | 0 | – | 38.7 | 38.3 | 3.5 | 3.0 |
| vanilla-empty | 1801 | 0 | 0 | 0.0 | 0 | – | 37.3 | 37.4 | 4.1 | 2.9 |
| extension-novel | 1802 | 1801 | 1801 | 5.6 | 1801 | 3.2 | 35.5 | 35.8 | 3.9 | 2.8 |
| extension-spread20 | 1802 | 1801 | 1801 | 5.6 | 1801 | 3.2 | 35.8 | 35.7 | 4.8 | 3.1 |
| extension-empty | 1801 | 1800 | 1801 | 5.4 | 1800 | 3.1 | 37.8 | 34.4 | 3.6 | 3.3 |
| limiter-novel | 1801 | 240 | 240 | 0.7 | 240 | 3.2 | 22.7 | 22.9 | 1.1 | 1.3 |
| limiter-spread20 | 1801 | 1800 | 1801 | 5.6 | 1800 | 3.2 | 35.5 | 39.5 | 2.8 | 2.8 |
| limiter-spread5 | 1801 | 943 | 935 | 3.0 | 943 | 3.2 | 28.1 | 32.4 | 2.3 | 3.1 |
| limiter-empty | 1802 | 240 | 240 | 0.7 | 240 | 3.1 | 20.2 | 22.3 | 0.8 | 1.1 |

**Appendix**

| Cell | Rate | Requests | Solr selects / 100 | 429 | Rows | p50 ms | p95 ms | CPU web % | CPU Solr % |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| budget20-spread5 | 10 | 1801 | 22.7 | 78 % | 400 | 24.6 | 49.2 | 24.9 | 1.5 |
| budget20-spread20 | 10 | 1802 | 78.1 | 22 % | 1401 | 41.6 | 53.4 | 33.1 | 3.4 |
| budget120-spread5 | 10 | 1801 | 100.3 | 0 % | 1800 | 44.3 | 53.6 | 35.7 | 2.7 |
| budget120-spread20 | 10 | 1802 | 100.4 | 0 % | 1801 | 44.1 | 54.4 | 35.7 | 3.2 |
| saturation-vanilla | 30 | 3601 | 100.1 | 0 % | 0 | 38.8 | 49.2 | 105.4 | 6.9 |
| saturation-extension | 30 | 3601 | 100.1 | 0 % | 3600 | 34.3 | 44.7 | 82.3 | 6.6 |

"Rows after GC" is the table after `latch:fixture:cache-gc` ran right after the cell. Nothing had
expired at that point (cell 3 minutes, lifetime 5 minutes), so the column cannot show what the GC
does. Checked separately the next morning: the 3600 expired rows of the last cell went to 0 in one GC run.

### Reading

- **Against new states the cache saves nothing and adds one row per request.** The extension
  costs exactly what vanilla costs, one Solr query per request (100.3 per 100 in both). Every
  request leaves a row of about 3.2 KB: 1800 rows and 5.6 MB in three minutes at 10 requests
  per second, 3600 rows and 11.8 MB in two minutes at 30. States that match nothing are stored
  the same way (5.4 MB). The cache's benefit for repeated states is the series above, not this one.
- **Garbage collection bounds the table, the lifetime does not.** Rows stay until the GC runs.
  At 10 new states per second, a 5-minute lifetime and the manual's 15-minute GC schedule, the
  table peaks at about 12 000 rows, about 38 MB (calculated, not measured as a steady state).
  Without the scheduler task it grows about 110 MB per hour.
- **The budget listener bounds one address, not a scraper.** From one address, 240 of 1800
  requests got through (60 per window over four windows); the rest were answered 429. Solr
  queries fell to 13.7 per 100 and cache rows to 240. Spread over 5 addresses, half got through
  (52.8 per 100). Over 20 addresses each one stays under its budget, and the same stream passed
  in full. A budget of 20 caught a fifth of the 20-address stream; a budget of 120 caught nothing
  at either spread.
- **A 429 is cheaper than a render, not free.** It is answered after TYPO3's bootstrap: the
  single-address cells still used 23 % web CPU for 1560 rejections and 240 renders, against 36 %
  for 1800 renders.
- **Saturation was not reached.** At 30 requests per second of new states the web container used
  about one core (vanilla 105 %, extension 82 %), and p95 stayed under 50 ms. Solr stayed under
  7 %; the render, not Solr, is the cost.
- **The passes agree.** Between pass 1 and pass 2, Solr queries moved by at most 0.4 per 100
  and p95 by at most 1.4 ms.

## Scraper, second night (2026-11-05)

Run of `Build/bench/matrix.sh load`, 19:41 to 20:07, 7 cells, none failed
(planning/notes/bot-defense-simulation-brief.md, "Second night", findings F3–F5). Machine:
2026-11-05 · Linux 7.0.0-42-generic · Intel(R) Core(TM) Ultra 7 155U · Docker version 29.9.3,
build 5457199. Same instance, data and direct route to the web container as the first night;
`novel` states only, each cell ran once. Docker pulled `grafana/k6:latest` again before the first
cell; the image was built 2026-10-24, before the first night.

**Garbage collection** (10 requests per second for 3 minutes, wait out the 5-minute lifetime,
60 s of fresh states, then `latch:fixture:cache-gc`)

| Requests | Rows written | Waited s | Fresh rows | Rows before GC | Rows after GC |
| --- | --- | --- | --- | --- | --- |
| 1802 | 1801 | 305 | 601 | 2402 | 601 |

**Saturation** (new states at rising rates, 2 minutes each; CPU 100 % = one core)

| Site | Rate | Requests | Dropped | Selects / 100 | p50 ms | p95 ms | p99 ms | Failed | CPU web % | CPU Solr % | CPU DB % |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| vanilla | 60 | 7201 | 0 | 100.1 | 68.1 | 93.9 | 115.6 | 0 | 379.1 | 24.6 | 34.0 |
| extension | 60 | 7202 | 0 | 100.1 | 79.4 | 86.1 | 92.5 | 0 | 399.4 | 24.1 | 49.4 |
| vanilla | 90 | 10792 | 9 | 100.0 | 87.0 | 252.5 | 288.9 | 0 | 682.2 | 41.5 | 62.2 |
| extension | 90 | 10801 | 0 | 100.0 | 76.4 | 97.2 | 126.7 | 0 | 602.3 | 45.1 | 76.2 |
| vanilla | 120 | 10728 | 3673 | 100.0 | 1132.8 | 1244.8 | 1304.0 | 0 | 714.9 | 42.7 | 67.0 |
| extension | 120 | 12737 | 1664 | 99.7 | 908.5 | 1022.5 | 1575.4 | 40 | 669.4 | 42.1 | 87.0 |

"Dropped" are k6's `dropped_iterations`: requests the schedule wanted to start but no virtual
user was free for (at most 100). The 40 failed requests at 120 were connections the web container
closed (`EOF`) during the run; its PHP-FPM log reports `pm.max_children` (8) reached.

### Reading

- **F3: the GC removes what has expired and keeps the rest.** All 1801 rows of the first run were
  past their lifetime and went; the 601 rows of the minute before the GC stayed. Rows live until
  a GC run, not until their lifetime ends.
- **F5: the table bound holds as rate × (lifetime + GC interval).** With the mechanism confirmed,
  the first night's estimate stands: about 12 000 rows and 38 MB at 10 new states per second, a
  5-minute lifetime and the 15-minute schedule (about 3.3 KB per row here). The sentence is in the
  Hardening chapter's GC step.
- **F4: the ceiling is the PHP worker pool, and the extension does not lower it.** Both sites
  served 60 and 90 requests per second; at 120 both fell behind (p50 around one second, thousands
  of dropped iterations). Eight FPM workers at about 80 ms per render give about 100 requests per
  second, which is where the knee sits; web CPU stopped near 700 % of 14 cores. Solr stayed under
  46 % of one core. A production pool sized for the host moves the knee; this run measures the
  dev container, not a server.
- **The extension's own cost is in the database.** At the same rate the DB container used more
  CPU for the extension (49 % against 34 % at 60, 87 % against 67 % at 120): one cache row written
  per new state. Web CPU and Solr were level with vanilla.
- **One pass cannot separate the sites at 90 and 120.** Vanilla's p95 of 252 ms at 90 against the
  extension's 97 ms, and the extension's 12 737 against 10 728 requests at 120, come from single
  runs past or at the knee, on a laptop. They do not show the extension as faster under load;
  they show it is not slower.
