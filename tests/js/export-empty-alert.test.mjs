import assert from 'node:assert/strict';
import path from 'node:path';
import { describe, it } from 'node:test';
import { pathToFileURL } from 'node:url';

const mod = await import(pathToFileURL(path.resolve('resources/js/pages/export-empty-alert.js')).href);
const {
    EXPORT_TRIGGER_SELECTOR,
    handleExportEmptyClick,
    isEmptyTrigger,
    setExportEmpty,
    setExportHref,
    syncExportEmpty,
} = mod;

function fakeDoc() {
    const byId = new Map();
    const doc = {
        defaultView: null,
        getElementById: (id) => byId.get(id) || null,
        createElement() {
            const node = makeEl(doc);
            return node;
        },
        byId,
    };
    return doc;
}

function makeEl(doc) {
    const attrs = {};
    const tag = 'BUTTON';
    const classes = new Set();
    const node = {
        ownerDocument: doc,
        tagName: tag,
        attrs,
        children: [],
        parentNode: null,
        hidden: false,
        className: '',
        textContent: '',
        firstChild: null,
        classList: {
            add: (...n) => n.forEach((x) => classes.add(x)),
            remove: (...n) => n.forEach((x) => classes.delete(x)),
            contains: (n) => classes.has(n),
        },
        classes,
        getAttribute: (n) => (n in attrs ? attrs[n] : null),
        setAttribute(n, v) {
            attrs[n] = String(v);
            if (n === 'id') {
                doc.byId.set(String(v), node);
            }
        },
        hasAttribute: (n) => n in attrs,
        removeAttribute: (n) => {
            delete attrs[n];
        },
        addEventListener() {},
        appendChild(c) {
            c.parentNode = node;
            node.children.push(c);
            node.firstChild = node.children[0];
        },
        after(sibling) {
            sibling.parentNode = node.parentNode;
            node.parentNode.children.splice(node.parentNode.children.indexOf(node) + 1, 0, sibling);
        },
        closest: (sel) => ((sel.includes('data-export-trigger') || sel === '[data-signatory-export]') && ('data-export-trigger' in attrs || 'data-signatory-export' in attrs) ? node : null),
        querySelectorAll: () => [],
    };
    Object.defineProperty(node, 'id', {
        get: () => attrs.id,
        set: (v) => node.setAttribute('id', v),
    });
    return node;
}

function trigger(doc, extra = {}, tagName = 'BUTTON') {
    const el = makeEl(doc);
    el.tagName = tagName;
    el.setAttribute('data-export-trigger', '');
    Object.entries(extra).forEach(([k, v]) => el.setAttribute(k, v));
    const parent = makeEl(doc);
    parent.children.push(el);
    el.parentNode = parent;
    return el;
}

function clickEvent(target) {
    return {
        target,
        prevented: false,
        immediate: false,
        preventDefault() {
            this.prevented = true;
        },
        stopImmediatePropagation() {
            this.immediate = true;
        },
        stopPropagation() {},
    };
}

describe('setExportEmpty (button)', () => {
    it('disables for real and round-trips', () => {
        const doc = fakeDoc();
        const el = trigger(doc);
        assert.equal(isEmptyTrigger(el), false);

        setExportEmpty(el, true);
        assert.equal(isEmptyTrigger(el), true);
        assert.equal(el.getAttribute('disabled'), '');
        assert.equal(el.getAttribute('aria-disabled'), 'true');
        assert.ok(el.classList.contains('is-disabled'));
        assert.equal(el.parentNode.children.length, 1, 'no notice element is inserted');
        assert.equal(el.getAttribute('aria-describedby'), null);

        setExportEmpty(el, false);
        assert.equal(isEmptyTrigger(el), false);
        assert.equal(el.getAttribute('disabled'), null);
        assert.equal(el.getAttribute('aria-disabled'), null);
        assert.ok(!el.classList.contains('is-disabled'));

        setExportEmpty(el, true);
        assert.equal(el.getAttribute('disabled'), '');
        assert.equal(el.parentNode.children.length, 1);
    });
});

describe('setExportEmpty (anchor)', () => {
    it('removes href into data-export-href and restores it', () => {
        const doc = fakeDoc();
        const el = trigger(doc, { href: '/export?x=1' }, 'A');

        setExportEmpty(el, true);
        assert.equal(el.getAttribute('href'), null);
        assert.equal(el.getAttribute('data-export-href'), '/export?x=1');
        assert.equal(el.getAttribute('tabindex'), '-1');
        assert.equal(el.getAttribute('aria-disabled'), 'true');
        assert.equal(el.getAttribute('role'), 'link');

        setExportEmpty(el, false);
        assert.equal(el.getAttribute('href'), '/export?x=1');
        assert.equal(el.getAttribute('data-export-href'), null);
        assert.equal(el.getAttribute('tabindex'), null);
        assert.equal(el.getAttribute('aria-disabled'), null);
    });

    it('restores a server-rendered inert anchor (no href)', () => {
        const doc = fakeDoc();
        const el = trigger(doc, { 'data-export-empty': '1', 'data-export-href': '/server', 'aria-disabled': 'true', tabindex: '-1' }, 'A');
        setExportEmpty(el, false);
        assert.equal(el.getAttribute('href'), '/server');
        assert.equal(el.getAttribute('data-export-href'), null);
    });

    it('setExportHref does not re-add href while empty, and applies it on enable', () => {
        const doc = fakeDoc();
        const el = trigger(doc, { href: '/a' }, 'A');
        setExportEmpty(el, true);
        setExportHref(el, '/b?f=1');
        assert.equal(el.getAttribute('href'), null);
        assert.equal(el.getAttribute('data-export-href'), '/b?f=1');
        setExportEmpty(el, false);
        assert.equal(el.getAttribute('href'), '/b?f=1');

        setExportHref(el, '/c');
        assert.equal(el.getAttribute('href'), '/c');
    });
});

describe('misc', () => {
    it('does not clear aria-disabled it did not set', () => {
        const doc = fakeDoc();
        const el = trigger(doc, { 'aria-disabled': 'true' });
        setExportEmpty(el, false);
        assert.equal(el.getAttribute('aria-disabled'), 'true');
    });

    it('handles null input', () => {
        assert.equal(isEmptyTrigger(null), false);
        setExportEmpty(null, true);
        setExportHref(null, '/x');
    });

    it('syncExportEmpty applies to every trigger in a root', () => {
        const doc = fakeDoc();
        const a = trigger(doc);
        const b = trigger(doc, { href: '/b' }, 'A');
        const root = { querySelectorAll: () => [a, b] };
        syncExportEmpty(root, true);
        assert.ok(isEmptyTrigger(a) && isEmptyTrigger(b));
        syncExportEmpty(root, false);
        assert.ok(!isEmptyTrigger(a) && !isEmptyTrigger(b));
        assert.equal(b.getAttribute('href'), '/b');
    });
});

describe('handleExportEmptyClick safety net', () => {
    it('silently swallows a click on an empty trigger without creating timers', () => {
        const doc = fakeDoc();
        const el = trigger(doc, { href: '/x' }, 'A');
        setExportEmpty(el, true);
        const realSetTimeout = globalThis.setTimeout;
        let timers = 0;
        globalThis.setTimeout = (...args) => {
            timers += 1;
            return realSetTimeout(...args);
        };
        try {
            const event = clickEvent(el);
            assert.equal(handleExportEmptyClick(event), true);
            assert.ok(event.prevented);
            assert.ok(event.immediate);
        } finally {
            globalThis.setTimeout = realSetTimeout;
        }
        assert.equal(timers, 0);
    });

    it('ignores triggers that have records', () => {
        const doc = fakeDoc();
        const el = trigger(doc);
        const event = clickEvent(el);
        assert.equal(handleExportEmptyClick(event), false);
        assert.equal(event.prevented, false);
        assert.equal(event.immediate, false);
    });
});

describe('trigger marker contract', () => {
    it('matches the shared data-export-trigger marker and the legacy signatory marker', () => {
        assert.ok(EXPORT_TRIGGER_SELECTOR.includes('[data-export-trigger]'));
        assert.ok(EXPORT_TRIGGER_SELECTOR.includes('[data-signatory-export]'));
    });

    it('swallows a click on an empty listing button marked only with data-export-trigger', () => {
        const doc = fakeDoc();
        const el = trigger(doc);
        el.removeAttribute('data-signatory-export');
        setExportEmpty(el, true);
        const event = clickEvent(el);
        assert.equal(handleExportEmptyClick(event), true);
        assert.ok(event.prevented);
        setExportEmpty(el, false);
        const event2 = clickEvent(el);
        assert.equal(handleExportEmptyClick(event2), false);
        assert.equal(event2.prevented, false);
    });
});
