#!/usr/bin/env bash
#
# Idempotent dev-instance bootstrap for the ddev project "latch" (D19, see
# planning/PLAN.md §6.4). Brings up TYPO3 14 + EXT:solr 14 + the latch_fixture
# dev-only extension, imports the Project Gutenberg catalogue for both
# fixture sites, and indexes everything into Solr.
#
# Usage:
#   Build/setup.sh                 # full Gutenberg catalogue on the main site
#   LATCH_LIMIT=2000 Build/setup.sh  # capped import, e.g. for a quick local run or CI
#
# Runs entirely through `ddev exec` / `ddev composer` - no PHP on the host.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

LATCH_LIMIT="${LATCH_LIMIT:-0}"
LATCH_SECOND_SITE_LIMIT="${LATCH_SECOND_SITE_LIMIT:-300}"
LATCH_RESTRICTED_COUNT="${LATCH_RESTRICTED_COUNT:-50}"

typo3() { ddev exec .Build/bin/typo3 "$@"; }

echo "==> ddev start"
ddev start

echo "==> ddev composer install"
ddev composer install

if [ ! -f config/system/settings.php ]; then
    echo "==> TYPO3 setup (first run)"
    # --create-site makes root page 1 and the site "main", which latch:fixture:setup builds on.
    typo3 setup \
        --no-interaction \
        --driver=mysqli \
        --host=db \
        --port=3306 \
        --dbname=db \
        --username=db \
        --password=db \
        --admin-username=admin \
        --admin-user-password='Latch-dev-2026!' \
        --admin-email=admin@example.org \
        --project-name='latch dev' \
        --create-site='https://latch.ddev.site/' \
        --server-type=apache \
        --force
else
    echo "==> TYPO3 already set up (config/system/settings.php exists), skipping typo3 setup"
fi

echo "==> extension:setup (installs latch_fixture, syncs the DB schema)"
typo3 extension:setup

# Dev instance only: Build/bench's spread pattern talks to the web container directly and presents
# its client addresses as X-Forwarded-For (traefik replaces a client's header with the peer address).
echo "==> reverseProxyIP = the ddev network (Build/bench scraper patterns)"
typo3 configuration:set SYS/reverseProxyIP "$(docker network inspect ddev_default --format '{{range .IPAM.Config}}{{.Subnet}}{{end}}')"
typo3 configuration:set SYS/reverseProxyHeaderMultiValue first

# Before anything renders: the compiled DI container, the Set registry and the TypoScript caches
# may predate the code and site configuration this run installs (a constructor changed, a Set
# renamed), and the index sub-requests below would run on the stale ones and fail for every item.
echo "==> cache:flush (caches must match the code and sites just installed)"
typo3 cache:flush

echo "==> Truncating tx_latchfixture_book (full rebuild, both sites)"
# `latch:fixture:import --truncate` only deletes rows for its own --pid (both
# fixture sites share this one table), which does not reset AUTO_INCREMENT.
# Solr's document id embeds the record uid, so a scoped delete + reimport
# assigns new uids and leaves the *previous* run's documents behind as
# orphans in Solr instead of overwriting them. setup.sh rebuilds both sites
# on every run, so it truncates the whole table once up front instead -
# keeps uids (and therefore Solr document ids) stable across reruns.
ddev mysql -e "TRUNCATE TABLE tx_latchfixture_book;" 2>/dev/null || true
# Permalinks and cached results point into the old books and the old index; a fresh fixture
# starts without them (and a stored format that changed between phases cannot linger).
ddev mysql -e "TRUNCATE TABLE tx_solrstatefulsearch_permalink; TRUNCATE TABLE cache_solr_stateful_search_results;" 2>/dev/null || true

echo "==> latch:fixture:setup (page tree, second site, members group)"
SETUP_OUTPUT="$(typo3 latch:fixture:setup)"
echo "$SETUP_OUTPUT"

MAIN_BOOKS_PID="$(echo "$SETUP_OUTPUT" | grep -o 'FIXTURE_MAIN_BOOKS_PID=[0-9]*' | cut -d= -f2)"
SECOND_BOOKS_PID="$(echo "$SETUP_OUTPUT" | grep -o 'FIXTURE_SECOND_BOOKS_PID=[0-9]*' | cut -d= -f2)"
MEMBERS_GROUP_UID="$(echo "$SETUP_OUTPUT" | grep -o 'FIXTURE_MEMBERS_GROUP_UID=[0-9]*' | cut -d= -f2)"

if [ -z "$MAIN_BOOKS_PID" ] || [ -z "$SECOND_BOOKS_PID" ] || [ -z "$MEMBERS_GROUP_UID" ]; then
    echo "Could not parse latch:fixture:setup output, aborting." >&2
    exit 1
fi

echo "==> latch:fixture:import (main site, pid=$MAIN_BOOKS_PID, limit=$LATCH_LIMIT)"
typo3 latch:fixture:import --pid="$MAIN_BOOKS_PID" --limit="$LATCH_LIMIT" --truncate

echo "==> latch:fixture:import (second site, pid=$SECOND_BOOKS_PID, limit=$LATCH_SECOND_SITE_LIMIT)"
typo3 latch:fixture:import --pid="$SECOND_BOOKS_PID" --limit="$LATCH_SECOND_SITE_LIMIT" --truncate

echo "==> Restricting $LATCH_RESTRICTED_COUNT main-site book(s) to the members group (uid=$MEMBERS_GROUP_UID)"
ddev mysql -e "UPDATE tx_latchfixture_book SET fe_group='${MEMBERS_GROUP_UID}' WHERE pid=${MAIN_BOOKS_PID} ORDER BY uid LIMIT ${LATCH_RESTRICTED_COUNT};"

echo "==> Clearing the Solr core (both fixture sites share core_en; keeps reruns from accumulating stale documents)"
ddev exec 'curl -s "http://solr:8983/solr/core_en/update?commit=true" -d "<delete><query>*:*</query></delete>"' >/dev/null

echo "==> latch:fixture:index (initializes + runs the Solr index queue on every fixture site)"
typo3 latch:fixture:index --batch-size=300

echo "==> cache:flush"
typo3 cache:flush

echo "==> Done."
echo "    Main search page:   https://latch.ddev.site/search"
echo "    Second search page: https://latch.ddev.site/second/search"
echo "    Solr admin:         https://latch.ddev.site:8984/solr/#/core_en"
