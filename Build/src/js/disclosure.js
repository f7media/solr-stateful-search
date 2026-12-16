// Disclosure memory and the option filter box.
//
// Facets are native <details>: they open and close without any script. The server renders a facet
// in use open; what it cannot know is which other panels the visitor opened. Those are remembered
// across region swaps, keyed by facet name, and so is an opened "show more".

/** @param {HTMLElement} root */
export function rememberOpenPanels(root) {
    const open = new Set();
    root.querySelectorAll('details[data-latch-facet-panel][open]').forEach((panel) => {
        open.add(panel.dataset.latchFacetPanel);
    });
    root.querySelectorAll('details[data-latch-facet-panel] .latch-more > details[open]').forEach((more) => {
        open.add(more.closest('[data-latch-facet-panel]')?.dataset.latchFacetPanel + '/more');
    });
    return open;
}

/** @param {HTMLElement} root @param {Set<string>} open */
export function restoreOpenPanels(root, open) {
    root.querySelectorAll('details[data-latch-facet-panel]').forEach((panel) => {
        const name = panel.dataset.latchFacetPanel ?? '';
        if (open.has(name)) {
            panel.open = true;
        }
        const more = panel.querySelector('.latch-more > details');
        if (more && open.has(name + '/more')) {
            more.open = true;
        }
    });
}

/**
 * The filter box narrows the options already rendered. It is hidden in the markup, because it
 * does nothing without a script, and revealed here.
 *
 * @param {HTMLElement} root
 */
export function enhanceFilterBoxes(root) {
    root.querySelectorAll('input[data-latch-filter-box]').forEach((box) => {
        if (!(box instanceof HTMLInputElement) || box.dataset.latchBound === '1') {
            return;
        }
        box.dataset.latchBound = '1';
        box.hidden = false;
        box.addEventListener('input', () => filterOptions(box));
    });
}

/** @param {HTMLInputElement} box */
function filterOptions(box) {
    const fieldset = box.closest('fieldset');
    if (!fieldset) {
        return;
    }
    const needle = box.value.trim().toLocaleLowerCase();
    fieldset.querySelectorAll('li.facet-option').forEach((item) => {
        if (item instanceof HTMLElement) {
            item.hidden = needle !== '' && !(item.textContent ?? '').toLocaleLowerCase().includes(needle);
        }
    });
    // Matches beyond the display limit must be visible too.
    const more = fieldset.querySelector('.latch-more > details');
    if (more instanceof HTMLDetailsElement && needle !== '') {
        more.open = true;
    }
}
