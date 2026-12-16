#!/usr/bin/env bash
# The scraper matrix of planning/notes/bot-defense-simulation-brief.md, run unattended:
# pass 1 over the core cells, pass 2 over the same cells reversed, then the appendix. The second
# night (load) measures the garbage collection and the rates where the render saturates.
#
#   Build/bench/matrix.sh [core|all|load]     default all; APPENDIX=0 is the same as core
#
# Env: DURATION (measured time per core cell, default 3m), PAUSE (seconds between cells, 30),
# ONLY (run only the cells whose id matches this regex), OUT (directory under out/, default
# scraper, for load scraper-load; a trial goes elsewhere, or the real run would skip its cells as
# done).
#
# Resumable: a cell whose result out/scraper/<id>.json exists is skipped, so after an abort the
# same command continues where it stopped. Every cell's result line goes to out/scraper/matrix.log
# with a timestamp. A failing cell is logged and the run continues; the exit code is non-zero at
# the end if any cell failed. The machine is held awake for the whole run (systemd-inhibit).
set -uo pipefail

if [[ -z "${MATRIX_INHIBITED:-}" ]] && command -v systemd-inhibit > /dev/null; then
    MATRIX_INHIBITED=1 exec systemd-inhibit --what=sleep:idle --who=matrix.sh --why="latch benchmark" "$0" "$@"
fi
cd "$(dirname "$0")"

scope="${1:-all}"
[[ "${APPENDIX:-1}" == 0 ]] && scope=core
duration="${DURATION:-3m}"
pause="${PAUSE:-30}"
only="${ONLY:-.}"
default_out=scraper
[[ "$scope" == load ]] && default_out=scraper-load
dir="out/${OUT:-$default_out}"
log="$dir/matrix.log"

# id  mode  pattern  clients  budget  rate  duration
core=(
    "vanilla-novel        vanilla novel  1  0  10 $duration"
    "vanilla-empty        vanilla empty  1  0  10 $duration"
    "extension-novel      scraper novel  1  0  10 $duration"
    "extension-spread20   scraper spread 20 0  10 $duration"
    "extension-empty      scraper empty  1  0  10 $duration"
    "limiter-novel        scraper novel  1  60 10 $duration"
    "limiter-spread20     scraper spread 20 60 10 $duration"
    "limiter-spread5      scraper spread 5  60 10 $duration"
    "limiter-empty        scraper empty  1  60 10 $duration"
)
appendix=(
    "budget20-spread5     scraper spread 5  20  10 $duration"
    "budget20-spread20    scraper spread 20 20  10 $duration"
    "budget120-spread5    scraper spread 5  120 10 $duration"
    "budget120-spread20   scraper spread 20 120 10 $duration"
    "saturation-vanilla   vanilla novel  1  0   30 2m"
    "saturation-extension scraper novel  1  0   30 2m"
)
# gc's duration is its first run; the cell then waits out the lifetime (about 5 min) and writes
# 60 s of fresh rows. The saturation steps rise per rate, vanilla first at each step.
load=(
    "gc                     scraper gc     1  0  10  3m"
    "saturation-vanilla-60  vanilla novel  1  0  60  2m"
    "saturation-extension-60 scraper novel 1  0  60  2m"
    "saturation-vanilla-90  vanilla novel  1  0  90  2m"
    "saturation-extension-90 scraper novel 1  0  90  2m"
    "saturation-vanilla-120 vanilla novel  1  0  120 2m"
    "saturation-extension-120 scraper novel 1 0  120 2m"
)

cells=()
if [[ "$scope" == load ]]; then
    for cell in "${load[@]}"; do cells+=("l-$cell"); done
else
    for cell in "${core[@]}"; do cells+=("p1-$cell"); done
    for ((i = ${#core[@]} - 1; i >= 0; i--)); do cells+=("p2-${core[$i]}"); done
    if [[ "$scope" == all ]]; then
        for cell in "${appendix[@]}"; do cells+=("a-$cell"); done
    fi
fi

seconds() {
    local d="$1"
    case "$d" in *m) echo $((${d%m} * 60)) ;; *s) echo "${d%s}" ;; *) echo "$d" ;; esac
}

mkdir -p "$dir"
todo=()
estimate=0
for cell in "${cells[@]}"; do
    read -r id _ _ _ _ _ time <<<"$cell"
    [[ "$id" =~ $only ]] || continue
    [[ -f "$dir/$id.json" ]] && continue
    todo+=("$cell")
    # warm-up 10 s, flush, GC and reads about 20 s, then the pause
    estimate=$((estimate + $(seconds "$time") + 30 + pause))
    # gc: the wait for the lifetime and the fresh run
    [[ "$id" == l-gc ]] && estimate=$((estimate + 300 + 70))
done
echo "$(date -Is) start: ${#todo[@]} of ${#cells[@]} cells to run, about $((estimate / 60)) min, until about $(date -d "+$estimate seconds" +%H:%M)" | tee -a "$log"

failed=0
for cell in "${todo[@]}"; do
    read -r id mode pattern clients budget rate time <<<"$cell"
    if line="$(NAME="${dir#out/}/$id" CLIENTS="$clients" BUDGET="$budget" ./run.sh "$mode" "$pattern" "$rate" "$time" 2> "$dir/$id.err" | tail -1)"; then
        echo "$(date -Is) $id $line" | tee -a "$log"
    else
        failed=$((failed + 1))
        echo "$(date -Is) $id FAILED: $(tail -3 "$dir/$id.err" | tr '\n' ' ')" | tee -a "$log"
    fi
    [[ "$cell" == "${todo[-1]}" ]] || sleep "$pause"
done

echo "$(date -Is) done: $((${#todo[@]} - failed)) cells measured, $failed failed" | tee -a "$log"
[[ "$failed" == 0 ]]
