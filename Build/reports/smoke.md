# Browser smoke test — client

Run 2026-12-09T15:04:38.469Z against `https://latch.ddev.site/search` (dev instance, Gutenberg fixture) in Chrome via puppeteer-core. 9/9 scenarios passed.

| Scenario | Result | Detail | ms |
|---|---|---|---|
| facet click swaps the results without a page load | pass | 1950 → 11 results, no navigation, live region: "Found 11 results in 1 milliseconds. Displaying results 1 to 10 of 11." | 1256 |
| two fast clicks in two facets keep both filters | pass | active filters after both clicks: language:en, categories:Novels | 1814 |
| pagination moves to page 2 and focuses the results | pass | list starts at 11, focus on the results region | 1260 |
| per page switches to 25 on change | pass | 25 results shown | 1231 |
| numeric range applies with its button | pass | 1950 → 568 results for 1800–1850 | 1264 |
| suggest offers terms and searches the picked one | pass | offered history, historical, history.world, historic…; picked "history" by keyboard | 1462 |
| a failed request falls back to a plain form submission | pass | client gave up, the native POST rendered the filtered page | 2005 |
| back navigation restores the filtered state | pass | back on the search page with 11 results | 3224 |
| link to this search shows a permalink that opens the same state | pass | /search?latch_p=fr-xi0tu8&cHash=656512c369c13f1afd23944d37a8716f2bbf9d5a67e859bbfa1b85e3eb48a274 opens 11 results | 2126 |
