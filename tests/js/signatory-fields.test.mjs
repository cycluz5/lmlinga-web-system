import assert from 'node:assert/strict';
import path from 'node:path';
import { describe, it } from 'node:test';
import { pathToFileURL } from 'node:url';

const mod = await import(pathToFileURL(path.resolve('resources/js/pages/signatory-fields.js')).href);
const { buildSignatoryUrl, normalizeSignatories } = mod;

const list = [
    { label: 'Prepared by:', name: 'Ana Cruz', designation: 'BHW', align: 'left', same_line: false },
    { label: 'Noted by:', name: '', designation: '', align: 'right', same_line: true },
];

describe('buildSignatoryUrl', () => {
    it('encodes the list with sequential indexes on a URL without a query string', () => {
        const url = buildSignatoryUrl('/export', list);
        assert.ok(url.startsWith('/export?'));
        assert.ok(url.includes('signatories[0][name]=Ana%20Cruz'));
        assert.ok(url.includes('signatories[0][align]=left'));
        assert.ok(url.includes('signatories[1][label]=Noted%20by%3A'));
        assert.ok(url.includes('signatories[1][align]=right'));
    });

    it('sends same_line only when checked and keeps blank values as present empty params', () => {
        const url = buildSignatoryUrl('/export', list);
        assert.ok(!url.includes('signatories[0][same_line]'));
        assert.ok(url.includes('signatories[1][same_line]=1'));
        assert.ok(url.includes('signatories[1][name]=&'));
        assert.ok(url.includes('signatories[1][designation]=&'));
    });

    it('appends to an existing query string and preserves filters', () => {
        const url = buildSignatoryUrl('/export?zone=2&year=2026', list);
        assert.ok(url.startsWith('/export?zone=2&year=2026&signatories['));
    });

    it('replaces existing signatories params, plain or encoded, including the old slot shape', () => {
        const url = buildSignatoryUrl(
            '/export?zone=2&signatories[noted_by][name]=Old&signatories%5B0%5D%5Blabel%5D=Old&signatories[0][name]=Old',
            list,
        );
        assert.ok(!url.includes('Old'));
        assert.ok(!url.includes('noted_by'));
        assert.equal(url.match(/signatories\[0\]\[name\]/g).length, 1);
        assert.ok(url.includes('zone=2'));
    });

    it('encodes special characters', () => {
        const url = buildSignatoryUrl('/export', [{ label: 'X', name: 'A&B=C #1 Ñ', designation: '', align: 'center' }]);
        assert.ok(url.includes('signatories[0][name]=A%26B%3DC%20%231%20%C3%91'));
        assert.ok(url.includes('signatories[0][align]=center'));
    });

    it('preserves the hash and falls back to left for unknown alignments', () => {
        const url = buildSignatoryUrl('/export?x=1#top', [{ label: 'L', name: 'N', designation: 'D', align: 'bogus' }]);
        assert.ok(url.endsWith('#top'));
        assert.ok(url.includes('signatories[0][align]=left'));
    });

    it('returns the bare URL for an empty or non-list value', () => {
        assert.equal(buildSignatoryUrl('/export?x=1', []), '/export?x=1');
        assert.equal(buildSignatoryUrl('/export', { prepared_by: { name: 'x' } }), '/export');
    });

    it('works with absolute URLs and caps at 6 rows', () => {
        const many = Array.from({ length: 8 }, (_, i) => ({ label: `L${i}`, name: '', designation: '', align: 'left' }));
        const url = buildSignatoryUrl('https://example.test/a/b?format=pdf', many);
        assert.ok(url.startsWith('https://example.test/a/b?format=pdf&signatories[0][label]=L0'));
        assert.ok(url.includes('signatories[5][label]=L5'));
        assert.ok(!url.includes('signatories[6]'));
    });
});

describe('normalizeSignatories (stored data)', () => {
    it('ignores the old 3-slot object shape', () => {
        assert.equal(normalizeSignatories({ prepared_by: { label: 'Prepared by:', name: 'x', designation: '' } }), null);
    });

    it('ignores null, strings and empty lists', () => {
        assert.equal(normalizeSignatories(null), null);
        assert.equal(normalizeSignatories('x'), null);
        assert.equal(normalizeSignatories([]), null);
        assert.equal(normalizeSignatories([1, 'a', null]), null);
    });

    it('accepts and fills defaults for the list shape', () => {
        const rows = normalizeSignatories([{ label: 'A', align: 'center', same_line: true }, { name: 5, align: 'nope' }]);
        assert.deepEqual(rows, [
            { label: 'A', name: '', designation: '', align: 'center', same_line: true },
            { label: '', name: '', designation: '', align: 'left', same_line: false },
        ]);
    });
});
