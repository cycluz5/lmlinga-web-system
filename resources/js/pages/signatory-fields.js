/**
 * Signatories on the printed report: a dynamic list of signature blocks
 * (label, name, position, alignment, "same line as previous"). The list is
 * remembered in the browser and appended to the export URL at click time as
 * `signatories[i][label|name|designation|align|same_line]`. The server
 * (PdfSignatureBlock) sanitizes and applies them; nothing is stored server-side.
 */

export const SIGNATORY_STORAGE_KEY = 'lmlinga.signatories.v2';
export const SIGNATORY_MAX = 6;
export const SIGNATORY_ALIGNS = ['left', 'center', 'right'];

const PARAM_PREFIX = /^signatories(?:\[|%5B)/i;
const TEXT_KEYS = ['label', 'name', 'designation'];

/**
 * Coerce an arbitrary value into a list of signatory rows, or null when it is
 * not the list shape (e.g. the old 3-slot object).
 *
 * @param {unknown} raw
 * @returns {Array<{label: string, name: string, designation: string, align: string, same_line: boolean}>|null}
 */
export function normalizeSignatories(raw) {
    if (!Array.isArray(raw)) {
        return null;
    }
    const rows = raw
        .filter((row) => row && typeof row === 'object' && !Array.isArray(row))
        .slice(0, SIGNATORY_MAX)
        .map((row) => ({
            label: typeof row.label === 'string' ? row.label : '',
            name: typeof row.name === 'string' ? row.name : '',
            designation: typeof row.designation === 'string' ? row.designation : '',
            align: SIGNATORY_ALIGNS.includes(row.align) ? row.align : 'left',
            same_line: row.same_line === true,
        }));
    return rows.length ? rows : null;
}

/**
 * Append `signatories[i][key]=value` params to a URL string, replacing any
 * existing signatories params and keeping every other param and the hash.
 *
 * @param {string} url
 * @param {Array<{label?: string, name?: string, designation?: string, align?: string, same_line?: boolean}>} signatories
 * @returns {string}
 */
export function buildSignatoryUrl(url, signatories) {
    const raw = String(url ?? '');
    const hashAt = raw.indexOf('#');
    const hash = hashAt >= 0 ? raw.slice(hashAt) : '';
    const beforeHash = hashAt >= 0 ? raw.slice(0, hashAt) : raw;
    const queryAt = beforeHash.indexOf('?');
    const base = queryAt >= 0 ? beforeHash.slice(0, queryAt) : beforeHash;
    const query = queryAt >= 0 ? beforeHash.slice(queryAt + 1) : '';

    const kept = query
        .split('&')
        .filter((pair) => pair !== '' && !PARAM_PREFIX.test(pair));

    const rows = Array.isArray(signatories) ? signatories.slice(0, SIGNATORY_MAX) : [];
    rows.forEach((row, i) => {
        if (!row || typeof row !== 'object') {
            return;
        }
        TEXT_KEYS.forEach((key) => {
            const value = typeof row[key] === 'string' ? row[key] : '';
            kept.push(`signatories[${i}][${key}]=${encodeURIComponent(value)}`);
        });
        const align = SIGNATORY_ALIGNS.includes(row.align) ? row.align : 'left';
        kept.push(`signatories[${i}][align]=${align}`);
        if (row.same_line === true) {
            kept.push(`signatories[${i}][same_line]=1`);
        }
    });

    return `${base}${kept.length ? `?${kept.join('&')}` : ''}${hash}`;
}

/** @param {ParentNode} root */
export function readSignatoryRows(root) {
    const rows = [];
    root.querySelectorAll('[data-signatory-row]').forEach((rowEl) => {
        const row = { label: '', name: '', designation: '', align: 'left', same_line: false };
        rowEl.querySelectorAll('[data-signatory-field]').forEach((input) => {
            const key = input.getAttribute('data-signatory-key');
            if (key === 'same_line') {
                row.same_line = Boolean(input.checked);
            } else if (key === 'align') {
                row.align = SIGNATORY_ALIGNS.includes(input.value) ? input.value : 'left';
            } else if (TEXT_KEYS.includes(key)) {
                row[key] = String(input.value ?? '');
            }
        });
        rows.push(row);
    });
    return rows;
}

function loadSaved(storage) {
    try {
        return normalizeSignatories(JSON.parse(storage.getItem(SIGNATORY_STORAGE_KEY) || 'null'));
    } catch {
        return null;
    }
}

function saveRows(storage, rows) {
    try {
        storage.setItem(SIGNATORY_STORAGE_KEY, JSON.stringify(rows));
    } catch {
        /* storage unavailable: the page still works */
    }
}

function getStorage(win) {
    try {
        return win.localStorage || null;
    } catch {
        return null;
    }
}

function parsePresets(fieldset) {
    try {
        const parsed = JSON.parse(fieldset.getAttribute('data-signatory-presets') || '{}');
        return parsed && typeof parsed === 'object' ? parsed : {};
    } catch {
        return {};
    }
}

function setRowValues(rowEl, row) {
    rowEl.querySelectorAll('[data-signatory-field]').forEach((input) => {
        const key = input.getAttribute('data-signatory-key');
        if (key === 'same_line') {
            input.checked = row.same_line === true;
        } else if (key in row) {
            input.value = String(row[key] ?? '');
        }
    });
}

/**
 * @param {Document} doc
 * @param {Window} win
 */
export function initSignatoryFields(doc = document, win = window) {
    if (!doc || doc.__lmlingaSignatoryBound) {
        return;
    }
    doc.__lmlingaSignatoryBound = true;

    const storage = getStorage(win);
    const fieldset = doc.querySelector('[data-signatory-fields]');
    const list = fieldset?.querySelector('[data-signatory-list]') ?? null;
    const template = fieldset?.querySelector('[data-signatory-template]') ?? null;
    const hasFields = () => doc.querySelector('[data-signatory-fields] [data-signatory-row]') !== null;

    const max = Number(fieldset?.getAttribute('data-signatory-max')) || SIGNATORY_MAX;
    const presets = fieldset ? parsePresets(fieldset) : {};

    const persist = () => {
        if (storage && fieldset) {
            saveRows(storage, readSignatoryRows(fieldset));
        }
    };

    const refresh = () => {
        if (!fieldset || !list) {
            return;
        }
        const rows = list.querySelectorAll('[data-signatory-row]');
        rows.forEach((rowEl, i) => {
            const wrap = rowEl.querySelector('[data-signatory-same-line-wrap]');
            const check = wrap?.querySelector('input');
            if (wrap) {
                wrap.hidden = i === 0;
            }
            if (check) {
                check.disabled = i === 0;
                if (i === 0) {
                    check.checked = false;
                }
            }
            const remove = rowEl.querySelector('[data-signatory-remove]');
            if (remove) {
                remove.disabled = rows.length <= 1;
            }
            rowEl.setAttribute('aria-label', `Signatory ${i + 1}`);
        });
        fieldset.querySelectorAll('[data-signatory-add]').forEach((btn) => {
            btn.disabled = rows.length >= max;
        });
    };

    const addRow = (row) => {
        if (!list || !template || list.querySelectorAll('[data-signatory-row]').length >= max) {
            return null;
        }
        const clone = template.content.firstElementChild.cloneNode(true);
        setRowValues(clone, row);
        list.appendChild(clone);
        return clone;
    };

    if (fieldset && list && template) {
        const saved = storage ? loadSaved(storage) : null;
        if (saved) {
            list.innerHTML = '';
            saved.forEach((row) => addRow(row));
        }
        refresh();

        fieldset.addEventListener('click', (event) => {
            const addBtn = event.target?.closest?.('[data-signatory-add]');
            if (addBtn) {
                const kind = addBtn.getAttribute('data-signatory-add');
                const preset = presets[kind];
                const rowEl = addRow({
                    label: preset?.label || '',
                    name: preset?.name || '',
                    designation: preset?.designation || '',
                    align: 'left',
                    same_line: false,
                });
                if (rowEl && kind === 'other') {
                    rowEl.querySelector('[data-signatory-key="label"]')?.focus();
                }
                refresh();
                persist();
                return;
            }
            const removeBtn = event.target?.closest?.('[data-signatory-remove]');
            if (removeBtn) {
                const rowEl = removeBtn.closest('[data-signatory-row]');
                if (rowEl && list.querySelectorAll('[data-signatory-row]').length > 1) {
                    rowEl.remove();
                    refresh();
                    persist();
                }
            }
        });
    }

    const onChange = (event) => {
        if (event.target?.closest?.('[data-signatory-field]')) {
            persist();
        }
    };
    doc.addEventListener('input', onChange);
    doc.addEventListener('change', onChange);

    // Capture phase: runs before a page's own click handler / navigation, after
    // that page may have rewritten the href or data-export-url from its filters.
    doc.addEventListener(
        'click',
        (event) => {
            const trigger = event.target?.closest?.('[data-signatory-export]');
            if (!trigger || !hasFields()) {
                return;
            }
            const rows = readSignatoryRows(fieldset);
            persist();

            if (String(trigger.tagName).toLowerCase() === 'a') {
                if (!trigger.hasAttribute('href')) {
                    return;
                }
                trigger.setAttribute('href', buildSignatoryUrl(trigger.getAttribute('href') || '', rows));
                return;
            }
            const holder = trigger.hasAttribute('data-export-url') ? trigger : trigger.closest('[data-export-url]');
            const current = holder?.getAttribute('data-export-url');
            if (holder && current) {
                holder.setAttribute('data-export-url', buildSignatoryUrl(current, rows));
            }
        },
        true,
    );
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initSignatoryFields(document, window);
}
