// Autocomplete for search inputs marked `data-latch-suggest`, as an ARIA 1.2 combobox.
//
// Suggestions come from this extension's endpoint: a POST to the current page URL with
// `X-Latch-Action: suggest`, answered as JSON. When the free-text guard is on, each suggestion carries
// a token; picking one submits the token with the term, so the server knows the term was offered.
// Only POST forms get the token field — a GET form (the search box on other pages) would put it in
// the URL, where the server does not read it anyway.
//
// Rendering uses text nodes only (no innerHTML), so a term cannot inject markup.

import { ACTION_HEADER, ACTION_SUGGEST, SUGGESTION_FIELD, SUGGEST_MIN_PREFIX_LENGTH } from './protocol.js';

const DEBOUNCE_MS = 150;

let instance = 0;

/** @param {ParentNode} scope */
export function bindSuggest(scope = document) {
    scope.querySelectorAll('input[data-latch-suggest]').forEach((input) => {
        if (input instanceof HTMLInputElement && input.dataset.latchSuggestBound !== '1') {
            bind(input);
        }
    });
}

/** @param {HTMLInputElement} input */
function bind(input) {
    input.dataset.latchSuggestBound = '1';
    const form = input.form;
    const listId = `latch-suggest-${++instance}`;
    const list = document.createElement('ul');
    list.id = listId;
    list.className = 'latch-suggest-list';
    list.setAttribute('role', 'listbox');
    list.hidden = true;
    input.insertAdjacentElement('afterend', list);

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', listId);

    let controller = null;
    let timer = 0;
    let active = -1;
    /** @type {{term: string, token?: string}[]} */
    let suggestions = [];

    const close = () => {
        list.hidden = true;
        list.replaceChildren();
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
        suggestions = [];
    };

    const choose = (index) => {
        const suggestion = suggestions[index];
        if (!suggestion || !form) {
            return;
        }
        input.value = suggestion.term;
        if (form.method.toLowerCase() === 'post') {
            tokenField(form).value = suggestion.token ?? '';
        }
        close();
        form.requestSubmit();
    };

    const highlight = (index) => {
        const options = [...list.children];
        if (options.length === 0) {
            return;
        }
        active = (index + options.length) % options.length;
        options.forEach((option, i) => option.setAttribute('aria-selected', String(i === active)));
        input.setAttribute('aria-activedescendant', options[active].id);
    };

    const render = (prefix) => {
        list.replaceChildren(...suggestions.map((suggestion, index) => {
            const option = document.createElement('li');
            option.id = `${listId}-${index}`;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.className = 'latch-suggest-option';
            label(option, suggestion.term, prefix);
            // mousedown, not click: it fires before the input loses focus and closes the list.
            option.addEventListener('mousedown', (event) => {
                event.preventDefault();
                choose(index);
            });
            return option;
        }));
        const open = suggestions.length > 0;
        list.hidden = !open;
        input.setAttribute('aria-expanded', String(open));
        active = -1;
    };

    const load = async (prefix) => {
        controller?.abort();
        controller = new AbortController();
        try {
            // The form's target, not this page: a search box on a content page (the vendor's
            // s:searchForm) points at the search page, whose TypoScript the vocabulary needs. A
            // cached content page carries none and answers 404 to any action.
            const response = await fetch(form?.action || window.location.href, {
                method: 'POST',
                body: new URLSearchParams({ q: prefix }),
                credentials: 'same-origin',
                headers: { [ACTION_HEADER]: ACTION_SUGGEST, Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                close();
                return;
            }
            const data = await response.json();
            if (input.value.trim() !== prefix) {
                return; // typed on meanwhile
            }
            suggestions = Array.isArray(data?.suggestions)
                ? data.suggestions.filter((s) => typeof s?.term === 'string')
                : [];
            render(prefix);
        } catch {
            // Aborted by a newer keystroke, or offline: no suggestions is the right answer.
        }
    };

    input.addEventListener('input', () => {
        // Typing invalidates a previously picked suggestion.
        if (form) {
            const field = form.querySelector(`input[name="${SUGGESTION_FIELD}"]`);
            if (field instanceof HTMLInputElement) {
                field.value = '';
            }
        }
        window.clearTimeout(timer);
        const prefix = input.value.trim();
        if (prefix.length < SUGGEST_MIN_PREFIX_LENGTH) {
            controller?.abort();
            close();
            return;
        }
        timer = window.setTimeout(() => void load(prefix), DEBOUNCE_MS);
    });

    input.addEventListener('keydown', (event) => {
        if (list.hidden) {
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            highlight(active + (event.key === 'ArrowDown' ? 1 : -1));
        } else if (event.key === 'Enter' && active >= 0) {
            event.preventDefault();
            choose(active);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            close();
        }
    });

    input.addEventListener('blur', () => close());
}

/** @param {HTMLFormElement} form */
function tokenField(form) {
    let field = form.querySelector(`input[name="${SUGGESTION_FIELD}"]`);
    if (!(field instanceof HTMLInputElement)) {
        field = document.createElement('input');
        field.type = 'hidden';
        field.name = SUGGESTION_FIELD;
        form.append(field);
    }
    return field;
}

/** The typed prefix in bold, the completion plain. */
function label(option, term, prefix) {
    const words = prefix.split(/\s+/);
    const last = words[words.length - 1] ?? '';
    const cut = term.toLocaleLowerCase().lastIndexOf(last.toLocaleLowerCase());
    if (last === '' || cut === -1) {
        option.textContent = term;
        return;
    }
    const strong = document.createElement('strong');
    strong.textContent = term.slice(0, cut + last.length);
    option.append(strong, document.createTextNode(term.slice(cut + last.length)));
}
