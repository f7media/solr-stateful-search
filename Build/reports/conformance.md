# TYPO3 conformance report — solr_stateful_search 0.1.0

Assessed 2026-09-24 with the `typo3-conformance` check recipes, target TYPO3 14.3 LTS (EXT:solr 14,
PHP 8.4/8.5). Plan Phase 6, `[semi]` gate line.

## Result

| Area | Result | Notes |
|---|---|---|
| File structure | pass | `ext_emconf.php`, `composer.json`, `Classes/`, `Configuration/`, `Resources/`, `Tests/`, `Documentation/`, CI (`.github/workflows/`). |
| Extension metadata | pass (fixed) | `ext_emconf.php` carried `declare(strict_types=1)`; removed — TER and older tooling read the file as plain configuration. Constraints: PHP 8.4.0–8.5.99, TYPO3 14.3, EXT:solr 14. |
| Strict types | pass | Every PHP file under `Classes/` and `Tests/` declares `strict_types`. |
| Implicit nullable parameters (PHP 8.4) | pass | None. |
| Code style | pass | php-cs-fixer, PER-CS 2.0 with the house rules (`.php-cs-fixer.dist.php`); gate check `cs`. |
| Static analysis | pass | PHPStan level 8 including `saschaegerer/phpstan-typo3` and `phpstan-phpunit`, **no baseline**. |
| Deprecated API | pass | CLI extension scanner with the core's matcher list (`Build/scripts/extension-scan.php`): 0 strong, 17 weak matches, all reviewed as name collisions (list in the script's docblock). |
| Dependency injection | pass (fixed) | `ConfigurationService` and `FrontendEnvironment` were fetched with `makeInstance`; now injected. The remaining `makeInstance` calls build vendor prototypes with runtime constructor arguments (`TypoScriptConfiguration`, `SearchRequest`, `SearchResultSetService`, `Search`, `QueryBuilder` with the plugin's configuration), which DI cannot provide. |
| `$GLOBALS` | pass, documented | Two reads, both deliberate: `SYS.encryptionKey` in `EncryptionKeyProvider` only (one injectable place), and `TYPO3_REQUEST` set by the seam-gate command in CLI as the workaround for EXT:solr 14 relying on that fallback in facet parsing (documented in Known limitations). |
| Cache usage | pass | No `has()` + `get()` pairs; entries are read once and checked. |
| Configuration location | pass | TypoScript in the Site Set `Configuration/Sets/SolrStatefulSearch/` (the TYPO3 13/14 way, not `Configuration/TypoScript/`); no FlexForms or TCA of its own (the dev fixture's TCA is not part of the package). |
| Fluid templates | pass | `Resources/Private/{Templates,Partials,Layouts}`; every vendor frontend template has a counterpart (`VendorCounterpartTest`); HTML valid (vnu, gate check `html`). |
| Bootstrap 5 | pass | No `data-toggle` / `data-dismiss` / `data-ride`; markup keeps EXT:solr 14's Bootstrap 5 classes; Bootstrap's script is not used. |
| XLIFF | pass (fixed) | All 20 keys referenced by the templates exist in `locallang.xlf` and `de.locallang.xlf`. Four unused keys removed (`facet.toggleLabel`, `results.announce`, `results.rateLimited`, `share.failed`). |
| Dead configuration | fixed | `settings.freeText.minLength` was defined and read by nothing (found while writing the docs); removed. |
| Accessibility | pass | axe-core, four states incl. the open combobox, 0 violations of any impact (`Build/reports/axe.md`); works without JavaScript. |
| Testing infrastructure | pass | PHPUnit unit (225) and functional (52) suites on typo3/testing-framework with a live Solr service; browser smoke (10 scenarios); CI jobs for lint, unit, functional (Solr service) and client. |
| Documentation | pass | RST for docs.typo3.org, renders warning-free in `render-guides` (gate check `docs`). |
| Packaging | pass | tailor artefact contains only the extension, required parts asserted (gate check `package`); `.gitattributes` export-ignore for composer dist. |

## Open, not blocking a first release

1. **Upstream issues for EXT:solr** (candidates collected in the plan's Known limitations): `TYPO3_REQUEST` fallback in `AbstractFacetParser`, date decoder erroring on invalid input, `NumericRangeFacetParser` reporting unrequested bounds as 0.0, `groupItemPaginate` rendering links nobody inserted, `maxPaginatorLinks = 0` default.
2. **`@internal` core middleware anchors** (`prepare-tsfe-rendering`, `csp-headers`): unavoidable today; `MiddlewareStackTest` fails if a core release moves them.
3. **Composer `support` metadata** (issues, source, docs URLs) waits for the public repository (plan Phase 8).
