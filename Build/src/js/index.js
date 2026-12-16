// solr_stateful_search client.
//
// Progressive enhancement over forms that work without it: every interaction is a POST form the
// server answers with a full page. With this module, the same POST runs in the background and only
// the changed regions are swapped. `html.latch-js` marks that the enhancement runs (the stylesheet
// uses it to hide submit buttons of auto-submitting facets); it is removed again when an
// interaction falls back to a plain submission.
//
// Browser floor: current Chromium, Firefox and Safari 16.4+ (ES2022, `:has()`, `requestSubmit`,
// `SubmitEvent.submitter`, `CSS.escape`). Older browsers get the no-JS behaviour, not an error:
// the module is loaded as `type="module"` and uses nothing that throws at parse time in them.

import { bindRoot } from './search.js';
import { enhanceFilterBoxes } from './disclosure.js';
import { bindSuggest } from './suggest.js';
import { bindShare } from './share.js';

function init() {
    const roots = [...document.querySelectorAll('[data-latch-root]')];
    if (roots.length > 0) {
        document.documentElement.classList.add('latch-js');
    }
    roots.forEach((root) => {
        if (root instanceof HTMLElement) {
            bindRoot(root);
            bindShare(root);
            enhanceFilterBoxes(root);
        }
    });
    bindSuggest(document);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
} else {
    init();
}
