// Submits this extension's forms in the background and swaps the page regions that changed.
//
// The server answers exactly what it would answer without JavaScript — the full page, rendered
// by EXT:solr's own controller — and the client replaces the regions it finds by name
// (`[data-latch-region]`) in the returned document. So there is one representation, one template
// set, and the no-JS path is the same request with a different header.
//
// Anything unexpected (a redirect, an error, a challenge page from an admission-control listener,
// a network failure) ends the enhancement for this interaction: the class `latch-js` is removed and
// the form is submitted natively, so the visitor gets whatever the server answers a plain browser.

import { collectState } from './state.js';
import { rememberOpenPanels, restoreOpenPanels, enhanceFilterBoxes } from './disclosure.js';
import { bindSuggest } from './suggest.js';
import { ACTION_HEADER, ACTION_SEARCH_HTML } from './protocol.js';

const FORM_SELECTOR = [
    'form[data-latch-facet]',
    'form[data-latch-search]',
    'form[data-latch-sorting]',
    'form[data-latch-perpage]',
    'form[data-latch-pagination]',
    'form[data-latch-remove]',
    'form[data-latch-remove-all]',
].join(',');

const STORAGE_PREFIX = 'latch:state:';

let sequence = 0;

/** @param {HTMLElement} root */
export function bindRoot(root) {
    ensureLiveRegion(root);

    root.addEventListener('submit', (event) => {
        const form = event.target instanceof HTMLFormElement ? event.target.closest(FORM_SELECTOR) : null;
        if (!form || !root.contains(form)) {
            return;
        }
        event.preventDefault();
        void submit(root, form, event.submitter instanceof HTMLElement ? event.submitter : null);
    });

    root.addEventListener('change', (event) => {
        const control = event.target;
        if (!(control instanceof HTMLInputElement || control instanceof HTMLSelectElement)) {
            return;
        }
        const form = control.form;
        if (!form || !form.matches(FORM_SELECTOR)) {
            return;
        }
        const autoSubmit = control instanceof HTMLSelectElement
            ? control.hasAttribute('data-latch-autosubmit')
            : (control.type === 'checkbox' || control.type === 'radio');
        if (autoSubmit && form.dataset.latchFacetType !== 'rangeNumeric' && form.dataset.latchFacetType !== 'rangeDate') {
            form.requestSubmit();
        }
    });

    restoreState(root);
}

/**
 * @param {HTMLElement} root
 * @param {HTMLFormElement} form
 * @param {HTMLElement|null} submitter
 */
async function submit(root, form, submitter) {
    const current = ++sequence;
    const body = collectState(root, form, submitter);
    const pagination = form.hasAttribute('data-latch-pagination');

    setBusy(root, true);
    let response;
    try {
        response = await fetch(form.action || window.location.href, {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: { [ACTION_HEADER]: ACTION_SEARCH_HTML, Accept: 'text/html' },
        });
    } catch {
        degrade(form, submitter);
        return;
    }

    if (current !== sequence) {
        return; // a later interaction superseded this one
    }

    // No answer of this extension redirects a state POST; whatever did (a login wall, a moved
    // page) is a navigation, not a region to swap.
    if (response.redirected) {
        window.location.assign(response.url);
        return;
    }

    if (!response.ok || !(response.headers.get('Content-Type') ?? '').includes('text/html')) {
        degrade(form, submitter);
        return;
    }

    const markup = await response.text();
    if (current !== sequence) {
        return;
    }

    const swapped = swapRegions(root, markup);
    setBusy(root, false);
    if (!swapped) {
        degrade(form, submitter);
        return;
    }

    remember(root, body);
    announce(root);
    if (pagination) {
        focusResults(root);
    }
}

/**
 * Replaces every `[data-latch-region]` of this root with the region of the same name from the
 * returned document's root with the same plugin id. Keeps disclosures the visitor opened and the
 * focused control where it still exists.
 *
 * @returns {boolean} false when the response did not contain this root (a different page)
 */
function swapRegions(root, markup) {
    const parsed = new DOMParser().parseFromString(markup, 'text/html');
    const next = parsed.querySelector(`[data-latch-root="${CSS.escape(root.dataset.latchRoot ?? '')}"]`);
    if (!next) {
        return false;
    }

    const openPanels = rememberOpenPanels(root);
    const focusedId = document.activeElement instanceof HTMLElement ? document.activeElement.id : '';

    root.querySelectorAll('[data-latch-region]').forEach((region) => {
        const replacement = next.querySelector(`[data-latch-region="${CSS.escape(region.dataset.latchRegion ?? '')}"]`);
        if (replacement) {
            region.replaceWith(document.importNode(replacement, true));
        }
    });

    restoreOpenPanels(root, openPanels);
    enhanceFilterBoxes(root);
    bindSuggest(root);

    if (focusedId !== '') {
        const focused = document.getElementById(focusedId);
        if (focused && root.contains(focused)) {
            focused.focus({ preventScroll: true });
        }
    }

    return true;
}

/** Hands the interaction back to the browser: plain form submission, server-rendered answer. */
function degrade(form, submitter) {
    document.documentElement.classList.remove('latch-js');
    HTMLFormElement.prototype.submit.call(withSubmitter(form, submitter));
}

/** `form.submit()` sends no submitter; carry its name/value as a hidden field. */
function withSubmitter(form, submitter) {
    if (submitter instanceof HTMLButtonElement && submitter.name) {
        const field = document.createElement('input');
        field.type = 'hidden';
        field.name = submitter.name;
        field.value = submitter.value;
        form.append(field);
    }
    return form;
}

function setBusy(root, busy) {
    root.querySelectorAll('[data-latch-region="results"]').forEach((region) => {
        region.setAttribute('aria-busy', String(busy));
    });
    if (busy) {
        speak(root, root.dataset.latchLoading ?? '');
    }
}

function ensureLiveRegion(root) {
    if (root.querySelector(':scope > [data-latch-live]')) {
        return;
    }
    const live = document.createElement('p');
    live.className = 'latch-visually-hidden';
    live.setAttribute('role', 'status');
    live.setAttribute('aria-live', 'polite');
    live.dataset.latchLive = '1';
    root.prepend(live);
}

/** Reads the new result summary (count or "no results") into the persistent live region. */
function announce(root) {
    const summary = root.querySelector('[data-latch-announce]');
    speak(root, (summary?.textContent ?? '').replace(/\s+/g, ' ').trim());
}

function speak(root, message) {
    const live = root.querySelector(':scope > [data-latch-live]');
    if (live) {
        live.textContent = message;
    }
}

/** After a page change the reading position moves to the top of the new results. */
function focusResults(root) {
    const results = root.querySelector('[data-latch-region="results"]');
    if (!(results instanceof HTMLElement)) {
        return;
    }
    results.setAttribute('tabindex', '-1');
    results.focus({ preventScroll: true });
    results.scrollIntoView({ block: 'start', behavior: 'smooth' });
}

// --- Restoring a state after a navigation ----------------------------------------------------
//
// The URL never changes while filtering, by design (a crawlable URL per state is what this
// extension removes). Coming back with the Back button would therefore show the unfiltered page.
// The last state posted is kept in sessionStorage per page and plugin on every successful swap
// and replayed when the page is reached by back/forward navigation. A page restored from the
// bfcache keeps its DOM and needs nothing.

function storageKey(root, pathname = window.location.pathname) {
    return STORAGE_PREFIX + pathname + '#' + (root.dataset.latchRoot ?? '');
}

function remember(root, body) {
    store(storageKey(root), body);
}

function store(key, body) {
    try {
        window.sessionStorage.setItem(key, new URLSearchParams(body).toString());
    } catch {
        // Storage may be unavailable (private mode, quota); the next page then shows as served.
    }
}

function restoreState(root) {
    const navigation = performance.getEntriesByType('navigation')[0];
    if (!navigation || navigation.type !== 'back_forward') {
        return;
    }
    let stored = null;
    try {
        stored = window.sessionStorage.getItem(storageKey(root));
    } catch {
        return;
    }
    if (stored !== null) {
        replayStored(root, stored);
    }
}

function replayStored(root, stored) {
    const form = root.querySelector('form[data-latch-remove-all], form[data-latch-search]');
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    void replay(root, form, new URLSearchParams(stored));
}

async function replay(root, form, body) {
    const current = ++sequence;
    setBusy(root, true);
    try {
        const response = await fetch(form.action || window.location.href, {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: { [ACTION_HEADER]: ACTION_SEARCH_HTML, Accept: 'text/html' },
        });
        if (current === sequence && response.ok && !response.redirected) {
            swapRegions(root, await response.text());
            announce(root);
        }
    } catch {
        // The page as served is a correct fallback.
    } finally {
        setBusy(root, false);
    }
}
