#!/usr/bin/env bash
#
# Phase gate for solr_stateful_search (plan §6.2 / §6.3): one check per `[auto]` gate line.
#
#   Build/gate.sh              all checks of the current phase
#   Build/gate.sh <name>...    selected checks, e.g. `Build/gate.sh phpstan unit`
#   Build/gate.sh --list       list the checks
#
# Runs through ddev locally and directly when CI is set (GitHub Actions sets CI=true). Exits non-zero
# on the first failing check and prints which one failed, so an unattended session can copy
# the output into HANDOFF.md verbatim.
#
# Each check runs in its own subshell with `set -e`, so its first failing command fails the check.
# Inside a check, keep commands out of `if`, `!`, `&&` and `||` lists unless their failure is
# handled right there: bash ignores `set -e` in those contexts.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

run() {
    if [[ -n "${CI:-}" ]]; then
        bash -c "$*"
    else
        ddev exec "$*"
    fi
}

# --- Phase 0 ------------------------------------------------------------------------------

check_composer() {
    run composer validate --no-check-lock --strict
    run composer install --no-progress --no-interaction
}

check_phpstan() {
    run php -d memory_limit=1G .Build/bin/phpstan analyse -c Build/phpstan/phpstan.neon --no-progress
}

check_cs() {
    run .Build/bin/php-cs-fixer check --config=.php-cs-fixer.dist.php --diff
}

check_unit() {
    run .Build/bin/phpunit -c Build/phpunit/UnitTests.xml
}

# Includes the D16 spike (Tests/Functional/Search/ScopedQueryFactoryTest.php): restricted and
# second-site terms absent from scoped suggest and stats, and an unscoped baseline proving the
# fixture would leak. Needs Solr (ddev service `solr` locally, a CI service in the pipeline).
check_functional() {
    run typo3DatabaseDriver=pdo_sqlite .Build/bin/phpunit -c Build/phpunit/FunctionalTests.xml
}

# No F7, pilot or project reference anywhere in the package. The plan's grep, verbatim, plus the
# directories that are not part of the package (build output, local instance, planning notes).
check_scrub() {
    local pattern='F7\\F7statefulsearch|f7ss|f7statefulsearch|f7solr|f7base|f7templates|f7firewall|f7contact|BotDefense|Detector|\b116\b|1561|5,266|7,748|1,719'
    local hits
    hits="$(grep -rniE "$pattern" --exclude-dir=.git --exclude-dir=.Build --exclude-dir=.ddev --exclude-dir=.idea \
        --exclude-dir=config --exclude-dir=var --exclude-dir=planning --exclude-dir=data --exclude-dir=node_modules --exclude-dir=out \
        --exclude=CHANGELOG.md --exclude=HANDOFF.md --exclude=composer.lock --exclude=gate.sh . || true)"
    if [[ -n "$hits" ]]; then
        echo "$hits"
        return 1
    fi
}

# Dev instance only (skipped in CI): the Gutenberg fixture imports, EXT:solr indexes it, and the
# fixture search page renders with this extension's templates enabled — broken facet behaviour
# is allowed at this phase, a fatal is not.
check_fixture() {
    [[ -n "${CI:-}" ]] && { echo "skipped in CI"; return 0; }
    LATCH_LIMIT="${LATCH_LIMIT:-2000}" Build/setup.sh
}

check_render() {
    [[ -n "${CI:-}" ]] && { echo "skipped in CI"; return 0; }
    local url="${LATCH_SEARCH_URL:-https://latch.ddev.site/search}"
    local body status
    body="$(curl -sk -w '\n%{http_code}' "$url")"
    status="${body##*$'\n'}"
    body="${body%$'\n'*}"
    if [[ "$status" != "200" ]]; then
        echo "$url answered $status"
        return 1
    fi
    if grep -qiE 'Oops, an error occurred|TYPO3 Exception|Fatal error|exception-message' <<<"$body"; then
        echo "$url rendered an error page"
        grep -oiE '(Oops, an error occurred|TYPO3 Exception|Fatal error)[^<]{0,200}' <<<"$body" | head -3
        return 1
    fi
    grep -q 'data-latch-' <<<"$body" || { echo "$url rendered, but not through this extension's templates"; return 1; }
    # The point of the rendering: no link on the page changes the search state.
    if grep -qE 'href="[^"]*tx_solr(%5B|\[)(filter|page|sort|resultsPerPage|groupPage)' <<<"$body"; then
        echo "$url still renders state-changing GET links:"
        grep -oE 'href="[^"]*tx_solr(%5B|\[)(filter|page|sort|resultsPerPage|groupPage)[^"]*"' <<<"$body" | head -3
        return 1
    fi
}

# Dev instance only (skipped in CI): every facet value of the fixture search page round-trips as a
# filter against the live index, in-process through EXT:solr's SearchResultSetService.
check_seamgate() {
    [[ -n "${CI:-}" ]] && { echo "skipped in CI"; return 0; }
    run .Build/bin/typo3 solr-stateful-search:seamgate --page "${LATCH_SEARCH_PAGE:-3}"
}

# Dev instance only (skipped in CI): the rendered fixture pages are valid HTML (Nu Html Checker,
# errors only), for the initial render and for a filtered state posted by a facet form.
check_html() {
    [[ -n "${CI:-}" ]] && { echo "skipped in CI"; return 0; }
    local dir url plugin
    dir="$(mktemp -d)"
    url="${LATCH_SEARCH_URL:-https://latch.ddev.site/search}"
    curl -sk "$url" > "$dir/initial.html"
    plugin="$(grep -oE 'name="latch_plugin" value="[0-9]+"' "$dir/initial.html" | head -1 | sed 's/.*value="//;s/"$//')"
    curl -sk -X POST "$url" -H "Origin: ${url%/*}" --data-urlencode "latch_plugin=$plugin" \
        --data-urlencode "tx_solr[filter][]=language:en" > "$dir/filtered.html"
    local status=0
    docker run --rm -v "$dir":/work ghcr.io/validator/validator:latest \
        vnu --errors-only --format gnu /work/initial.html /work/filtered.html || status=$?
    rm -rf "$dir"
    return $status
}

# Dev instance only (skipped in CI), the tool half of a [semi] gate line: axe-core on the fixture
# pages, no violation of any impact; writes Build/reports/axe.md for the human look.
check_a11y() {
    [[ -n "${CI:-}" ]] && { echo "skipped in CI"; return 0; }
    cd Build
    [[ -d node_modules ]] || npm ci --no-audit --no-fund --loglevel=error
    npm run a11y --silent >/dev/null || { echo "axe found violations, see Build/reports/axe.md"; return 1; }
}

# The client (Phase 4): lint, build, the committed assets are exactly what the sources build to, and
# the size budget holds. Runs locally and in CI (needs Node 20+).
check_client() {
    cd Build
    [[ -d node_modules ]] || npm ci --no-audit --no-fund --loglevel=error
    npm run lint --silent
    npm run build --silent
    npm run size --silent
    cd "$ROOT"
    # status, not diff: an output file that was never committed is a difference too.
    if [[ -n "$(git status --porcelain -- Resources/Public)" ]]; then
        git status --short -- Resources/Public
        echo "Resources/Public differs from what Build/src builds to: run 'cd Build && npm run build' and commit"
        return 1
    fi
}

# Dev instance only (skipped in CI), the tool half of a [semi] gate line: the browser smoke test
# of the client; writes Build/reports/smoke.md as the run log.
check_smoke() {
    [[ -n "${CI:-}" ]] && { echo "skipped in CI"; return 0; }
    cd Build
    [[ -d node_modules ]] || npm ci --no-audit --no-fund --loglevel=error
    npm run smoke --silent >/dev/null || { echo "smoke scenarios failed, see Build/reports/smoke.md"; return 1; }
}

# The TER artefact: tailor packs an export of HEAD, so the archive holds what composer's dist holds
# (`.gitattributes` export-ignore decides) and nothing from the working directory, such as the
# local dev instance. Uncommitted changes are not in it. Allows only the extension's own files at
# the top level and requires the ones an installable extension cannot do without. Leaves the zip
# in place when PACKAGE_KEEP is set; the publish workflow uploads exactly that file.
check_package() {
    local required=(Classes Configuration Resources composer.json ext_emconf.php ext_localconf.php ext_tables.sql LICENSE)
    local allowed='^(Classes|Configuration|Documentation|Resources|composer\.json|ext_emconf\.php|ext_localconf\.php|ext_tables\.sql|ext_conf_template\.txt|LICENSE|README\.md|CHANGELOG\.md|UPGRADING\.md)$'
    local zip entries unexpected version export=.Build/package-export
    version="$(sed -n "s/.*'version' => '\([^']*\)'.*/\1/p" ext_emconf.php)"
    rm -rf "$export" tailor-version-artefact
    mkdir -p "$export"
    git archive HEAD | tar -x -C "$export"
    run .Build/bin/tailor create-artefact --path="$export" "$version" solr_stateful_search >/dev/null
    rm -rf "$export"
    zip="tailor-version-artefact/solr_stateful_search_${version}.zip"
    entries="$(unzip -Z1 "$zip" | cut -d/ -f1 | sort -u)"
    [[ -n "${PACKAGE_KEEP:-}" ]] || rm -rf tailor-version-artefact
    local name
    for name in "${required[@]}"; do
        grep -qx "$name" <<<"$entries" || { echo "the TER artefact is missing $name"; return 1; }
    done
    unexpected="$(grep -vE "$allowed" <<<"$entries" || true)"
    if [[ -n "$unexpected" ]]; then
        echo "unexpected top-level entries in the TER artefact:"
        echo "$unexpected"
        return 1
    fi
    echo "artefact contains: $(tr '\n' ' ' <<<"$entries")"
}

# TYPO3's extension scanner over Classes/, Configuration/ and ext_*.php: no strong match (weak,
# name-based matches are listed; see the script's docblock for the reviewed ones).
check_scanner() {
    local output status=0
    output="$(run php Build/scripts/extension-scan.php 2>&1)" || status=$?
    # The weak matches are reviewed (see the script's docblock): show them only with a failure.
    if [[ $status -ne 0 ]]; then
        echo "$output"
        return 1
    fi
    tail -1 <<<"$output"
}

# Every wire name in Protocol, the templates and the client sources is in the Reference chapter.
check_reference() {
    run php Build/scripts/reference-check.php
}

# The documentation renders with the official TYPO3 docs container without a single warning.
# Needs Docker on the host; runs locally and in CI.
check_docs() {
    local status=0
    docker run --rm -v "$ROOT":/project ghcr.io/typo3-documentation/render-guides:latest \
        --no-progress --fail-on-log Documentation | tail -1 || status=$?
    rm -rf "$ROOT/Documentation-GENERATED-temp"
    return "$status"
}

ALL=(composer phpstan cs unit functional scrub client package scanner reference docs fixture render seamgate html a11y smoke)

if [[ "${1:-}" == "--list" ]]; then
    printf '%s\n' "${ALL[@]}"
    exit 0
fi

checks=("$@")
[[ ${#checks[@]} -eq 0 ]] && checks=("${ALL[@]}")

for check in "${checks[@]}"; do
    echo "::: gate: $check"
    set +e
    (set -e; "check_$check")
    status=$?
    set -e
    if [[ $status -ne 0 ]]; then
        echo "::: gate FAILED: $check"
        exit 1
    fi
done
echo "::: gate green: ${checks[*]}"
