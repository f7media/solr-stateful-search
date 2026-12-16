// "Link to this search": mints a permalink in the background and shows its URL in place.
//
// Without this module the form posts normally and the server redirects to the permalink, so the
// address bar holds the link. Here the same POST asks for JSON and the URL is shown in a read-only
// field with a copy button, without leaving the page.

import { ACTION_FIELD, ACTION_HEADER, ACTION_PERMALINK } from './protocol.js';
/** @param {HTMLElement} root */
export function bindShare(root) {
    root.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-latch-share')) {
            return;
        }
        event.preventDefault();
        void mint(form);
    });

    root.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-latch-share-copy]') : null;
        if (button instanceof HTMLButtonElement) {
            void copy(button);
        }
    });
}

/** @param {HTMLFormElement} form */
async function mint(form) {
    const body = new URLSearchParams();
    new FormData(form).forEach((value, name) => {
        if (name !== ACTION_FIELD) {
            body.append(name, String(value));
        }
    });

    let data = null;
    try {
        const response = await fetch(form.action || window.location.href, {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: { [ACTION_HEADER]: ACTION_PERMALINK, Accept: 'application/json' },
        });
        data = response.ok ? await response.json() : null;
    } catch {
        data = null;
    }

    if (typeof data?.url !== 'string') {
        // Let the server answer the way it answers a browser without scripting.
        HTMLFormElement.prototype.submit.call(form);
        return;
    }

    const result = form.querySelector('[data-latch-share-result]');
    const field = form.querySelector('[data-latch-share-url]');
    if (result instanceof HTMLElement && field instanceof HTMLInputElement) {
        field.value = data.url;
        result.hidden = false;
        field.focus();
        field.select();
    }
}

/** @param {HTMLButtonElement} button */
async function copy(button) {
    const field = button.closest('form')?.querySelector('[data-latch-share-url]');
    if (!(field instanceof HTMLInputElement) || field.value === '') {
        return;
    }
    try {
        await navigator.clipboard.writeText(field.value);
        const label = button.textContent;
        button.textContent = button.dataset.latchCopied ?? label;
        window.setTimeout(() => { button.textContent = label; }, 2000);
    } catch {
        // No clipboard permission: the selected field is still there to copy by hand.
        field.select();
    }
}
