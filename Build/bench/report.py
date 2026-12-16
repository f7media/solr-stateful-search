#!/usr/bin/env python3
"""Prints the scraper matrix (matrix.sh) as Markdown tables for results.md.

    python3 Build/bench/report.py [out/scraper] > out/scraper/report.md
    python3 Build/bench/report.py out/scraper-load > out/scraper-load/report.md

Numbers only, no judgement: core cells per pass side by side with the delta between the passes,
the result cache and CPU per cell, the appendix, the machine line; for the load run the garbage
collection cell and the saturation steps. Missing cells print as a dash; a section none of whose
cells exist is left out.
"""
import json
import platform
import subprocess
import sys
from datetime import date
from pathlib import Path

CORE = ['vanilla-novel', 'vanilla-empty', 'extension-novel', 'extension-spread20', 'extension-empty',
        'limiter-novel', 'limiter-spread20', 'limiter-spread5', 'limiter-empty']
APPENDIX = ['budget20-spread5', 'budget20-spread20', 'budget120-spread5', 'budget120-spread20',
            'saturation-vanilla', 'saturation-extension']
RATES = [60, 90, 120]

root = Path(sys.argv[1] if len(sys.argv) > 1 else Path(__file__).parent / 'out' / 'scraper')
# The cells' results; k6's own summaries (*.k6.json) sit next to them.
cells = {path.stem: json.loads(path.read_text()) for path in root.glob('*.json') if not path.name.endswith('.k6.json')}


def value(cell, key, scale=1.0, digits=1):
    if cell is None or cell.get(key) is None:
        return '–'
    return f'{cell[key] * scale:.{digits}f}' if digits else f'{round(cell[key] * scale)}'


def share_429(cell):
    return '–' if cell is None else f"{100 * cell['r429'] / cell['requests']:.0f} %"


def delta(a, b, key):
    if a is None or b is None or a.get(key) is None or b.get(key) is None:
        return '–'
    return f'{b[key] - a[key]:+.1f}'


def row(*columns):
    print('| ' + ' | '.join(str(c) for c in columns) + ' |')


def present(*ids):
    return any(i in cells for i in ids)


def machine():
    cpu = next((line.split(':', 1)[1].strip() for line in Path('/proc/cpuinfo').read_text().splitlines()
                if line.startswith('model name')), platform.processor())
    docker = subprocess.run(['docker', '--version'], capture_output=True, text=True).stdout.strip()
    return f'{date.today().isoformat()} · Linux {platform.release()} · {cpu} · {docker}'


def core():
    print('Core, cost per request (pass 1 · pass 2 · delta)')
    print()
    row('Cell', 'Selects/100 P1', 'P2', 'Δ', 'Hits P1', '429 P1', 'P2', 'p50 ms P1', 'P2', 'p95 ms P1', 'P2', 'Δ p95')
    row(*['---'] * 12)
    for name in CORE:
        a, b = cells.get(f'p1-{name}'), cells.get(f'p2-{name}')
        row(name, value(a, 'solr_selects_per_100'), value(b, 'solr_selects_per_100'), delta(a, b, 'solr_selects_per_100'),
            value(a, 'hit_ratio', digits=2), share_429(a), share_429(b),
            value(a, 'p50_ms'), value(b, 'p50_ms'), value(a, 'p95_ms'), value(b, 'p95_ms'), delta(a, b, 'p95_ms'))
    print()

    print('Core, result cache after the run and container CPU (pass 1 · pass 2; CPU 100 % = one core)')
    print()
    row('Cell', 'Requests P1', 'Rows P1', 'P2', 'MB P1', 'KB / row', 'CPU web % P1', 'P2', 'CPU Solr % P1', 'P2')
    row(*['---'] * 10)
    for name in CORE:
        a, b = cells.get(f'p1-{name}'), cells.get(f'p2-{name}')
        per_row = '–' if not a or not a['rows'] else f"{a['bytes'] / a['rows'] / 1024:.1f}"
        row(name, value(a, 'requests', digits=0), value(a, 'rows', digits=0), value(b, 'rows', digits=0),
            value(a, 'bytes', 1 / 1024 / 1024), per_row,
            value(a, 'cpu_web'), value(b, 'cpu_web'), value(a, 'cpu_solr'), value(b, 'cpu_solr'))
    print()


def appendix():
    print('Appendix')
    print()
    row('Cell', 'Rate', 'Requests', 'Solr selects / 100', '429', 'Rows', 'p50 ms', 'p95 ms', 'CPU web %', 'CPU Solr %')
    row(*['---'] * 10)
    for name in APPENDIX:
        a = cells.get(f'a-{name}')
        row(name, value(a, 'rate', digits=0), value(a, 'requests', digits=0), value(a, 'solr_selects_per_100'),
            share_429(a), value(a, 'rows', digits=0), value(a, 'p50_ms'), value(a, 'p95_ms'),
            value(a, 'cpu_web'), value(a, 'cpu_solr'))
    print()


def gc():
    a = cells['l-gc']
    print('Garbage collection: a novel run writes rows, the cell waits until they have expired, a 60 s run')
    print("writes fresh rows, then the caching framework's GC runs")
    print()
    row('Rate', 'Requests (first run)', 'Rows written', 'Waited s', 'Fresh rows', 'Rows before GC', 'Rows after GC')
    row(*['---'] * 7)
    row(value(a, 'rate', digits=0), value(a, 'requests', digits=0), value(a, 'rows', digits=0),
        value(a, 'gc_wait_s', digits=0), value(a, 'rows_fresh', digits=0),
        value(a, 'gc_rows_before', digits=0), value(a, 'gc_rows_after', digits=0))
    print()


def saturation():
    print('Saturation: new states at rising rates, 2 min each (CPU 100 % = one core)')
    print()
    row('Site', 'Rate', 'Requests', 'Dropped', 'Solr selects / 100', 'p50 ms', 'p95 ms', 'p99 ms', 'Failed checks',
        'CPU web %', 'CPU Solr %', 'CPU DB %')
    row(*['---'] * 12)
    for rate in RATES:
        for site in ('vanilla', 'extension'):
            a = cells.get(f'l-saturation-{site}-{rate}')
            row(site, rate, value(a, 'requests', digits=0), value(a, 'dropped_iterations', digits=0),
                value(a, 'solr_selects_per_100'), value(a, 'p50_ms'), value(a, 'p95_ms'), value(a, 'p99_ms'),
                value(a, 'failed_checks', digits=0), value(a, 'cpu_web'), value(a, 'cpu_solr'), value(a, 'cpu_db'))
    print()


print(f'Machine: {machine()}')
log = root / 'matrix.log'
if log.exists():
    lines = log.read_text().splitlines()
    starts = [line.split()[0] for line in lines if ' start: ' in line]
    ends = [line.split()[0] for line in lines if ' done: ' in line]
    if starts:
        print(f'Run: {starts[0]} → {ends[-1] if ends else "not finished"}')
print()

if present(*(f'p{n}-{name}' for n in (1, 2) for name in CORE)):
    core()
if present(*(f'a-{name}' for name in APPENDIX)):
    appendix()
if 'l-gc' in cells:
    gc()
if present(*(f'l-saturation-{site}-{rate}' for site in ('vanilla', 'extension') for rate in RATES)):
    saturation()

failed = [line for line in (log.read_text().splitlines() if log.exists() else []) if ' FAILED: ' in line]
if failed:
    print('Failed cells (from matrix.log):')
    print()
    for line in failed:
        print(f'- `{line}`')
