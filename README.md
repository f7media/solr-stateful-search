# Solr Stateful Search

TYPO3 extension `solr_stateful_search` (Composer package
[`f7media/solr-stateful-search`](https://packagist.org/packages/f7media/solr-stateful-search))
for [EXT:solr](https://github.com/TYPO3-Solr/ext-solr).

EXT:solr renders every facet combination as a crawlable link, and none of
those combinations is ever cached: each one is a live Solr query plus a full
render. Link-following crawlers, and increasingly AI crawlers, walk that
graph mechanically. This extension removes the graph instead of policing the
traffic it produces:

- facets, sorting and pagination become POST forms, so there is no link left
  to follow;
- the old `tx_solr` URL grammar is closed on the pages it renders: a legacy
  filter URL is redirected to the clean page before any search runs;
- opt-in permalinks share one state as a stable URL;
- opt-in, a result cache reuses the rendered page of a repeated state, and a
  budget per client address answers `429` above a limit.

## Does it fit?

Check first whether robots.txt, `nofollow` and one rule at your CDN, WAF or
reverse proxy already solve the problem: that is cheaper than replacing
templates. This extension is for sites that have no such layer to configure,
or whose crawlers ignore the polite signals, and whose findability does not
depend on indexed filter combinations.

It leaves link-following crawlers nothing to follow and turns old filter
URLs into redirects. It does not stop a script that posts the forms like a
browser: against never-seen filter combinations it costs what plain EXT:solr
costs. That remains the job of a WAF or an edge layer.

## Requirements

PHP 8.4 or 8.5, TYPO3 14.3 LTS, EXT:solr 14.

## Installation

```bash
composer require f7media/solr-stateful-search
```

Activate the Set `f7media/solr-stateful-search` on the site, update the
database schema, and roll rendering out page by page.

## Documentation

The [manual on docs.typo3.org](https://docs.typo3.org/p/f7media/solr-stateful-search/main/en-us/)
covers installation, configuration, templates, events, permalinks,
hardening, known limitations and the architecture.

## Source and issues

Development happens on
[GitHub](https://github.com/f7media/solr-stateful-search); please report
problems in its issue tracker. The release packages ship the built client
script only; its sources are in `Build/src/` of the repository, the checks
behind every release in `Build/gate.sh`.

## License

GPL-2.0-or-later, see [`LICENSE`](LICENSE).
