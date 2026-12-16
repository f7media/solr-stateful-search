// Builds the POST body for a form of this extension from the live DOM.
//
// A facet form's hidden inputs carry the other facets' state *as of the last render*. Two fast
// clicks in two facets would therefore lose the first: the second form was rendered before the
// first click's response arrived. So for facet forms the body is rebuilt from what the page shows
// now — every option facet's checked controls — plus the form's own hidden state for everything
// that is not an option control (query, sorting, plugin, hierarchy and range filters).
//
// Forms whose meaning is a transition (remove a chip, remove all, new query, page, sorting,
// per page) post exactly what the server rendered into them: rebuilding those from checked boxes
// would re-add the very filter a chip removes.

/** Facet form types whose options are checkbox/radio controls named `…[filter][]`. */
export const OPTION_FACET_TYPES = new Set(['options', 'single', 'toggle', 'prefixGrouped']);

const FILTER_NAME = /\[filter\]\[\]$/;

/**
 * @param {HTMLElement} root  the `[data-latch-root]` element
 * @param {HTMLFormElement} form
 * @param {HTMLElement|null} submitter  the button that submitted the form, if any
 * @returns {URLSearchParams}
 */
export function collectState(root, form, submitter) {
    const body = new URLSearchParams();
    const own = new FormData(form);
    if (submitter instanceof HTMLButtonElement && submitter.name) {
        own.append(submitter.name, submitter.value);
    }

    if (!isOptionFacetForm(form)) {
        own.forEach((value, name) => body.append(name, String(value)));
        return body;
    }

    const optionFacets = new Set(optionFacetForms(root).map((f) => f.dataset.latchFacet));

    // The form's own fields, minus filter values of option facets: those come from the live
    // controls below, including this form's own checked ones.
    own.forEach((value, name) => {
        if (FILTER_NAME.test(name) && optionFacets.has(facetOf(String(value)))) {
            return;
        }
        body.append(name, String(value));
    });

    for (const facetForm of optionFacetForms(root)) {
        facetForm.querySelectorAll('input[type="checkbox"]:checked, input[type="radio"]:checked').forEach((input) => {
            if (FILTER_NAME.test(input.name)) {
                body.append(input.name, input.value);
            }
        });
    }

    return body;
}

/** @param {HTMLFormElement} form */
export function isOptionFacetForm(form) {
    return OPTION_FACET_TYPES.has(form.dataset.latchFacetType ?? '');
}

/** @param {HTMLElement} root */
function optionFacetForms(root) {
    return [...root.querySelectorAll('form[data-latch-facet]')].filter(isOptionFacetForm);
}

/** `facet:value` → `facet` (only the first colon separates, as in EXT:solr). */
function facetOf(filter) {
    const colon = filter.indexOf(':');
    return colon === -1 ? '' : filter.slice(0, colon);
}
