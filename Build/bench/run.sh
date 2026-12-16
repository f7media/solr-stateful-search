#!/usr/bin/env bash
# Runs one benchmark cell against the ddev instance `latch` and prints one result line.
#
#   Build/bench/run.sh <vanilla|extension|bypass> <A|B> [rate] [duration]
#   Build/bench/run.sh <vanilla|scraper> <novel|spread|empty> [rate] [duration]
#   Build/bench/run.sh scraper gc [rate] [duration]
#
# Env: CLIENTS (spread: number of client addresses, default 20), BUDGET (scraper: the fixture's
# SearchBudgetListener, requests per client per WINDOW seconds; 0 = off, the default), WINDOW
# (default 60), NAME (result name under out/, default <mode>-<mix or pattern>).
#
# Mixes: the result cache is emptied and a 30 s warm-up runs at the same rate, filling the cache,
# so the measured run sees the steady state. Patterns: a 10 s warm-up (opcache, PHP-FPM workers),
# then the result cache is emptied and the measured run starts at a state index the warm-up
# never reaches, so every row in the cache afterwards is the measured run's. The limiter is off
# during the warm-up; for the measured run its counters are emptied and the budget is written to
# var/latch-budget, which the listener reads per request (no container restart), and removed after.
# After the run the result cache table is read.
#
# gc measures the caching framework's garbage collection instead of a pattern: a novel run of
# [duration] writes rows, the cell waits until the last of them has expired, a 60 s novel run
# writes fresh ones, then latch:fixture:cache-gc runs. Expected: the first run's rows go, the
# fresh ones stay. (GC right after a pattern cell removes nothing: no row has expired yet.)
#
# Solr's own request counter (handler /select of core_en) is read around the measured run only;
# the result cache table after it; container CPU is sampled during it. out/<name>.k6.json is
# k6's summary, out/<name>.json the cell's result, written last: a cell whose result exists is
# complete (matrix.sh relies on that).
set -euo pipefail
cd "$(dirname "$0")"

mode="$1"; kind="$2"; rate="${3:-10}"; duration="${4:-2m}"
clients="${CLIENTS:-20}"; budget="${BUDGET:-0}"; window="${WINDOW:-60}"
budget_file=../../var/latch-budget
name="${NAME:-$mode-$kind}"
public="https://latch.ddev.site"
case "$kind" in
    A|B) mix="$kind"; pattern=""; warmup=30s; base="$public"; host="" ;;
    # The patterns go to the web container directly: traefik would replace spread's
    # X-Forwarded-For with k6's own address. Same route for every pattern cell, vanilla included.
    novel|spread|empty) mix=""; pattern="$kind"; warmup=10s; base="http://ddev-latch-web"; host="latch.ddev.site" ;;
    gc) mix=""; pattern=novel; warmup=10s; base="http://ddev-latch-web"; host="latch.ddev.site" ;;
    *) echo "second argument: mix A or B, pattern novel, spread or empty, or gc" >&2; exit 2 ;;
esac
case "$mode/${pattern:+pattern}" in
    vanilla/*) target="$base/second/search"; site=vanilla ;;
    extension/|bypass/) target="$base/search"; site=extension ;;
    scraper/pattern) target="$base/search"; site=extension ;;
    *) echo "modes: vanilla, extension or bypass with a mix; vanilla or scraper with a pattern" >&2; exit 2 ;;
esac
if [[ "$kind" == gc && ("$mode" != scraper || "$budget" != 0) ]]; then
    echo "gc runs in mode scraper without a budget" >&2
    exit 2
fi
if [[ "$budget" != 0 && "$mode" != scraper ]]; then
    echo "BUDGET applies to mode scraper only (the limiter listens on this extension's event)" >&2
    exit 2
fi

router="$(docker network inspect ddev_default --format '{{range .Containers}}{{if eq .Name "ddev-router"}}{{.IPv4Address}}{{end}}{{end}}' | cut -d/ -f1)"
selects() {
    docker exec ddev-latch-solr curl -s 'http://localhost:8983/solr/admin/metrics' \
        | awk '/^solr_core_requests_total\{category="QUERY",core="core_en",handler="\/select",internal="false"/ {print int($2)}'
}
sql() {
    docker exec ddev-latch-db mariadb -udb -pdb db -N -e "$1"
}
flush_results() {
    sql 'DELETE FROM cache_solr_stateful_search_results; DELETE FROM cache_solr_stateful_search_results_tags;'
}
flush_budget() {
    sql 'DELETE FROM cache_latch_search_budget; DELETE FROM cache_latch_search_budget_tags;'
}
cache_table() {
    sql 'SELECT COUNT(*), COALESCE(SUM(LENGTH(content)), 0) FROM cache_solr_stateful_search_results' | tr '\t' ' '
}
# k6 <duration> <summary file> [offset]
k6() {
    docker run --rm --network ddev_default --add-host "latch.ddev.site:$router" -v "$PWD:/bench" --user "$(id -u)" \
        -e TARGET="$target" -e MODE="$mode" -e MIX="$mix" -e STATES="/bench/states-$site.json" \
        -e HOST="$host" -e PATTERN="$pattern" -e FACETS="/bench/facets-$site.json" -e CLIENTS="$clients" -e OFFSET="${3:-0}" \
        -e RATE="$rate" -e DURATION="$1" \
        grafana/k6 run --quiet --summary-export="/bench/$2" /bench/bench.k6.js > /dev/null
}

for s in vanilla:"$public/second/search" extension:"$public/search"; do
    [[ -f "states-${s%%:*}.json" ]] || NODE_TLS_REJECT_UNAUTHORIZED=0 node --no-warnings states.mjs "${s#*:}" "${s%%:*}" > "states-${s%%:*}.json"
    [[ -f "facets-${s%%:*}.json" ]] || NODE_TLS_REJECT_UNAUTHORIZED=0 node --no-warnings states.mjs "${s#*:}" "${s%%:*}" facets > "facets-${s%%:*}.json"
done

mkdir -p "$(dirname "out/$name")"
warm="$(dirname "out/$name")/warmup-$(basename "$name").k6.json"
rm -f "out/$name.json" "$budget_file"
# An aborted cell must not leave the limiter on for the next one.
trap 'rm -f "$budget_file"; [[ -z "${sampler:-}" ]] || kill "$sampler" 2>/dev/null || true' EXIT
if [[ -z "$pattern" ]]; then
    flush_results
    k6 "$warmup" "$warm"
else
    k6 "$warmup" "$warm"
    flush_results
    if [[ "$budget" != 0 ]]; then
        flush_budget
        echo "$budget $window" > "$budget_file"
    fi
fi

# CPU of the three containers, one sample about every 10 s (docker stats itself takes ~2 s).
stats="out/$name.cpu"
: > "$stats"
(
    while :; do
        docker stats --no-stream --format '{{.Name}} {{.CPUPerc}}' ddev-latch-web ddev-latch-solr ddev-latch-db >> "$stats"
        sleep 8
    done
) &
sampler=$!

before="$(selects)"
k6 "$duration" "out/$name.k6.json" 100000
after="$(selects)"
kill "$sampler" 2>/dev/null || true
wait "$sampler" 2>/dev/null || true
rm -f "$budget_file"
read -r rows bytes <<<"$(cache_table)"

# gc: wait until every row of the run has expired, write fresh rows, collect garbage.
gc_wait=0; rows_fresh=0; gc_before=0; gc_after=0
if [[ "$kind" == gc ]]; then
    last="$(sql 'SELECT COALESCE(MAX(expires), 0) FROM cache_solr_stateful_search_results')"
    gc_wait=$((last + 5 - $(date +%s)))
    (( gc_wait <= 0 )) || sleep "$gc_wait"
    k6 60s "out/$name.fresh.k6.json" 200000
    read -r total _ <<<"$(cache_table)"
    rows_fresh=$((total - rows))
    read -r gc_before gc_after <<<"$(ddev exec .Build/bin/typo3 latch:fixture:cache-gc | tr -d "\r" | sed -E 's/rows_before=([0-9]+) rows_after=([0-9]+)/\1 \2/')"
fi

python3 - "out/$name" "$mode" "$kind" "$clients" "$budget" "$rate" "$((after - before))" "$rows" "$bytes" \
    "$gc_wait" "$rows_fresh" "$gc_before" "$gc_after" <<'PY'
import json, sys
from collections import defaultdict
out, mode, kind, clients, budget, rate, selects, rows, bytes_, gc_wait, rows_fresh, gc_before, gc_after = sys.argv[1:14]
m = json.load(open(out + '.k6.json'))['metrics']
requests = int(m['http_reqs']['count'])
duration = m['http_req_duration']
count = lambda name: int(m.get(name, {}).get('count', 0))
cpu = defaultdict(list)
for line in open(out + '.cpu'):
    container, percent = line.split()
    cpu[container.removeprefix('ddev-latch-')].append(float(percent.rstrip('%')))
mean = lambda name: round(sum(cpu[name]) / len(cpu[name]), 1) if cpu[name] else None
result = {
    'mode': mode, 'kind': kind, 'clients': int(clients) if kind == 'spread' else 1, 'budget': int(budget),
    'rate': int(rate),
    'requests': requests, 'solr_selects': int(selects),
    'solr_selects_per_100': round(100 * int(selects) / requests, 1),
    'p50_ms': round(duration['med'], 1), 'p95_ms': round(duration['p(95)'], 1), 'p99_ms': round(duration['p(99)'], 1),
    'hit_ratio': round(count('cache_hit') / requests, 2), 'r429': count('rejected_429'),
    'rows': int(rows), 'bytes': int(bytes_),
    'dropped_iterations': count('dropped_iterations'),
    'cpu_web': mean('web'), 'cpu_solr': mean('solr'), 'cpu_db': mean('db'),
    'failed_checks': m.get('checks', {}).get('fails', 0),
}
if kind == 'gc':
    result |= {'gc_wait_s': int(gc_wait), 'rows_fresh': int(rows_fresh),
               'gc_rows_before': int(gc_before), 'gc_rows_after': int(gc_after)}
label = (f"{mode:9} {kind:6}" + (f" N={result['clients']:<2}" if kind == 'spread' else '     ')
         + (f" budget={result['budget']:<3}" if result['budget'] else ''))
print(f"{label}  requests={requests:5d}  solr_selects_per_100={result['solr_selects_per_100']:6.1f}  "
      f"p50_ms={result['p50_ms']:7.1f}  p95_ms={result['p95_ms']:7.1f}  hit_ratio={result['hit_ratio']:4.2f}  "
      f"r429={result['r429']}  rows={result['rows']}  bytes={result['bytes']}  dropped={result['dropped_iterations']}  "
      f"cpu_web={result['cpu_web']}  cpu_solr={result['cpu_solr']}  failed_checks={result['failed_checks']}"
      + (f"  gc_wait_s={result['gc_wait_s']}  rows_fresh={result['rows_fresh']}  "
         f"gc_rows_before={result['gc_rows_before']}  gc_rows_after={result['gc_rows_after']}" if kind == 'gc' else ''))
json.dump(result, open(out + '.json', 'w'), indent=1)
PY
