/**
 * Export screens: when there is nothing to export, the Export trigger is truly
 * inert and gray.
 *
 * - <button> triggers get the real `disabled` attribute.
 * - <a> triggers have no `disabled`, so the `href` is removed (kept in
 *   `data-export-href` so it can be restored) and `tabindex="-1"` is set.
 * - Both get `data-export-empty="1"`, `aria-disabled="true"`, `is-disabled`.
 *
 * The capture-phase click guard below is only a safety net: it silently swallows
 * a click that still reaches an empty trigger (preventDefault +
 * stopImmediatePropagation), so nothing navigates or downloads.
 */

export const EXPORT_EMPTY_ATTR = 'data-export-empty';
export const EXPORT_HREF_ATTR = 'data-export-href';
export const EXPORT_TRIGGER_SELECTOR = '[data-export-trigger], [data-signatory-export]';

const DISABLED_CLASSES = ['is-disabled', 'lml-export-btn-disabled'];

/** @param {Element | null | undefined} el */
export function isEmptyTrigger(el) {
    return Boolean(el && typeof el.getAttribute === 'function' && el.getAttribute(EXPORT_EMPTY_ATTR) === '1');
}

/** @param {Element} el */
function isAnchor(el) {
    return String(el.tagName || '').toLowerCase() === 'a';
}

/**
 * Mark or unmark a trigger as "nothing to export" (fully inert when marked).
 *
 * @param {Element | null | undefined} el
 * @param {boolean} empty
 */
export function setExportEmpty(el, empty) {
    if (!el || typeof el.setAttribute !== 'function') {
        return;
    }
    const anchor = isAnchor(el);

    if (empty) {
        el.setAttribute(EXPORT_EMPTY_ATTR, '1');
        el.setAttribute('aria-disabled', 'true');
        DISABLED_CLASSES.forEach((name) => el.classList?.add(name));
        if (anchor) {
            const href = el.getAttribute('href');
            if (href !== null && href !== '') {
                el.setAttribute(EXPORT_HREF_ATTR, href);
            }
            el.removeAttribute('href');
            el.setAttribute('tabindex', '-1');
            if (!el.getAttribute('role')) {
                el.setAttribute('role', 'link');
            }
        } else {
            el.setAttribute('disabled', '');
        }
        return;
    }

    const wasEmpty = isEmptyTrigger(el);
    el.removeAttribute(EXPORT_EMPTY_ATTR);
    if (!wasEmpty) {
        return;
    }
    // Only undo what the empty state set; a page may disable for its own reasons.
    el.removeAttribute('aria-disabled');
    DISABLED_CLASSES.forEach((name) => el.classList?.remove(name));
    if (anchor) {
        const saved = el.getAttribute(EXPORT_HREF_ATTR);
        if (saved) {
            el.setAttribute('href', saved);
        }
        el.removeAttribute(EXPORT_HREF_ATTR);
        el.removeAttribute('tabindex');
    } else {
        el.removeAttribute('disabled');
    }
}

/**
 * Point an export link at a new URL. While the trigger is empty the URL is only
 * stored (data-export-href) so no href is re-added to the inert anchor.
 *
 * @param {Element | null | undefined} el
 * @param {string} url
 */
export function setExportHref(el, url) {
    if (!el || typeof el.setAttribute !== 'function') {
        return;
    }
    if (isEmptyTrigger(el) && isAnchor(el)) {
        el.setAttribute(EXPORT_HREF_ATTR, url);
        el.removeAttribute('href');
        return;
    }
    el.setAttribute('href', url);
}

/**
 * Apply the empty state to every export trigger inside `root`.
 *
 * @param {ParentNode | null | undefined} root
 * @param {boolean} empty
 */
export function syncExportEmpty(root, empty) {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return;
    }
    root.querySelectorAll(EXPORT_TRIGGER_SELECTOR).forEach((el) => setExportEmpty(el, empty));
}

/**
 * Capture-phase safety net. Returns true when the event was swallowed.
 *
 * @param {Event} event
 */
export function handleExportEmptyClick(event) {
    const trigger = event?.target?.closest?.(EXPORT_TRIGGER_SELECTOR);
    if (!trigger || !isEmptyTrigger(trigger)) {
        return false;
    }
    event.preventDefault();
    event.stopImmediatePropagation?.();
    event.stopPropagation?.();
    return true;
}

/** @param {Document} doc */
export function initExportEmptyAlert(doc = document) {
    if (!doc || typeof doc.addEventListener !== 'function' || doc.__lmlingaExportEmptyBound) {
        return;
    }
    doc.__lmlingaExportEmptyBound = true;
    doc.addEventListener('click', (event) => handleExportEmptyClick(event), true);
}

if (typeof document !== 'undefined') {
    initExportEmptyAlert(document);
}
