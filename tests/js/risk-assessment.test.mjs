/**
 * Risk Assessment pure helpers — exclusive "None" logic + date filter.
 * Zero-dependency Node test runner (no jsdom).
 */

import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

const moduleUrl = pathToFileURL(
    path.resolve('resources/js/pages/risk-assessment.js')
).href;

const {
    applyNoneExclusiveLogic,
    syncOthersField,
    syncNoneLock,
    formHasData,
    emptySectionKeys,
    SECTION_LABELS,
    filterHistoryByDate,
    isCustomRangeReady,
    calculateBmi,
    calculateBmiStatus,
    bmiStatusFromValue,
    calculateBpStatus,
} = await import(moduleUrl);

function makeCheckbox({ value, checked = false, none = false }) {
    return {
        type: 'checkbox',
        value,
        checked,
        disabled: false,
        hasAttribute(name) {
            return none && name === 'data-risk-assess-none';
        },
    };
}

function makeGroup(inputs) {
    return {
        getAttribute(name) {
            return name === 'data-none-key' ? 'none' : null;
        },
        querySelectorAll(selector) {
            if (selector === 'input[type="checkbox"]') {
                return inputs;
            }
            return [];
        },
    };
}

describe('applyNoneExclusiveLogic', () => {
    it('clears other conditions when None is selected', () => {
        const chest = makeCheckbox({ value: 'chest_pain', checked: true });
        const none = makeCheckbox({ value: 'none', none: true });
        const group = makeGroup([chest, none]);

        none.checked = true;
        applyNoneExclusiveLogic(group, none);

        assert.equal(chest.checked, false);
        assert.equal(none.checked, true);
    });

    it('clears None when another condition is selected', () => {
        const chest = makeCheckbox({ value: 'chest_pain' });
        const none = makeCheckbox({ value: 'none', checked: true, none: true });
        const group = makeGroup([chest, none]);

        chest.checked = true;
        applyNoneExclusiveLogic(group, chest);

        assert.equal(none.checked, false);
        assert.equal(chest.checked, true);
    });

    it('allows empty selection (optional assessment)', () => {
        const chest = makeCheckbox({ value: 'chest_pain' });
        const none = makeCheckbox({ value: 'none', none: true });
        const group = makeGroup([chest, none]);

        applyNoneExclusiveLogic(group, chest);

        assert.equal(chest.checked, false);
        assert.equal(none.checked, false);
    });
});

describe('filterHistoryByDate', () => {
    const rows = [
        { id: 'RA-001', conducted_at: '2026-06-08' },
        { id: 'RA-002', conducted_at: '2026-05-01' },
        { id: 'RA-003', conducted_at: '2025-10-08' },
    ];
    const today = '2026-06-15';

    it('returns all rows for empty / All Dates', () => {
        assert.equal(filterHistoryByDate(rows, '', { today }).length, 3);
        assert.equal(filterHistoryByDate(rows, null, { today }).length, 3);
        assert.equal(filterHistoryByDate(rows, 'all', { today }).length, 3);
    });

    it('filters This Month by calendar month', () => {
        const filtered = filterHistoryByDate(rows, 'this_month', { today });
        assert.equal(filtered.length, 1);
        assert.equal(filtered[0].id, 'RA-001');
    });

    it('filters Last 3 Months with rolling inclusive window', () => {
        const filtered = filterHistoryByDate(rows, 'last_3_months', { today });
        assert.equal(filtered.length, 2);
        assert.deepEqual(
            filtered.map((row) => row.id),
            ['RA-001', 'RA-002']
        );
    });

    it('filters This Year by calendar year', () => {
        const filtered = filterHistoryByDate(rows, 'this_year', {
            today: '2026-08-09',
        });
        assert.equal(filtered.length, 2);
        assert.deepEqual(
            filtered.map((row) => row.id),
            ['RA-001', 'RA-002']
        );
    });

    it('applies Custom range with inclusive From/To bounds', () => {
        const filtered = filterHistoryByDate(rows, 'custom', {
            from: '2026-05-01',
            to: '2026-06-08',
            today,
        });
        assert.equal(filtered.length, 2);
        assert.deepEqual(
            filtered.map((row) => row.id),
            ['RA-001', 'RA-002']
        );

        const singleDay = filterHistoryByDate(rows, 'custom', {
            from: '2026-06-08',
            to: '2026-06-08',
            today,
        });
        assert.equal(singleDay.length, 1);
        assert.equal(singleDay[0].id, 'RA-001');
    });

    it('does not apply incomplete or invalid Custom range', () => {
        assert.equal(
            filterHistoryByDate(rows, 'custom', {
                from: '2026-05-01',
                today,
            }).length,
            3
        );
        assert.equal(
            filterHistoryByDate(rows, 'custom', {
                from: '2026-06-30',
                to: '2026-06-01',
                today,
            }).length,
            3
        );
    });

    it('does not mutate source assessment rows', () => {
        const snapshot = structuredClone(rows);
        filterHistoryByDate(rows, 'this_month', { today });
        filterHistoryByDate(rows, 'custom', {
            from: '2026-05-01',
            to: '2026-05-01',
            today,
        });
        assert.deepEqual(rows, snapshot);
    });
});

describe('isCustomRangeReady', () => {
    it('requires both bounds and From <= To', () => {
        assert.equal(isCustomRangeReady('2026-05-01', '2026-06-08'), true);
        assert.equal(isCustomRangeReady('2026-05-01', ''), false);
        assert.equal(isCustomRangeReady('', '2026-06-08'), false);
        assert.equal(isCustomRangeReady('2026-06-30', '2026-06-01'), false);
    });
});

describe('calculateBmi', () => {
    it('calculates 178 cm + 55 kg as 17.4', () => {
        assert.equal(calculateBmi(178, 55), '17.4');
        assert.equal(calculateBmi('178', '55'), '17.4');
    });

    it('returns empty for missing, zero, or invalid inputs', () => {
        assert.equal(calculateBmi('', 55), '');
        assert.equal(calculateBmi(178, ''), '');
        assert.equal(calculateBmi(0, 55), '');
        assert.equal(calculateBmi(178, 0), '');
        assert.equal(calculateBmi(-170, 55), '');
        assert.equal(calculateBmi('abc', 55), '');
    });
});

describe('calculateBpStatus', () => {
    it('classifies approved BP examples', () => {
        assert.equal(calculateBpStatus(118, 76), 'NORMAL');
        assert.equal(calculateBpStatus(124, 76), 'ELEVATED');
        assert.equal(calculateBpStatus(111, 80), 'STAGE 1 HYPERTENSION');
        assert.equal(calculateBpStatus(135, 75), 'STAGE 1 HYPERTENSION');
        assert.equal(calculateBpStatus(145, 82), 'STAGE 2 HYPERTENSION');
        assert.equal(calculateBpStatus(181, 100), 'SEVERE HYPERTENSION');
    });

    it('returns empty when either reading is missing or invalid', () => {
        assert.equal(calculateBpStatus('', 76), '');
        assert.equal(calculateBpStatus(118, ''), '');
        assert.equal(calculateBpStatus('x', 76), '');
    });
});

describe('bmiStatusFromValue', () => {
    it('maps BMI to the project standard, with 30+ Obese (no gap above 35)', () => {
        assert.equal(bmiStatusFromValue('18.4'), 'Underweight');
        assert.equal(bmiStatusFromValue('18.5'), 'Normal');
        assert.equal(bmiStatusFromValue('24.9'), 'Normal');
        assert.equal(bmiStatusFromValue('25.0'), 'Overweight');
        assert.equal(bmiStatusFromValue('29.9'), 'Overweight');
        assert.equal(bmiStatusFromValue('30.0'), 'Obese');
        assert.equal(bmiStatusFromValue('34.9'), 'Obese');
        assert.equal(bmiStatusFromValue('35.0'), 'Obese');
        assert.equal(bmiStatusFromValue('40'), 'Obese');
        assert.equal(bmiStatusFromValue(''), '');
    });
});

describe('calculateBmiStatus', () => {
    it('derives Underweight from 178 cm + 55 kg', () => {
        assert.equal(calculateBmiStatus(178, 55), 'Underweight');
    });
});

describe('syncOthersField', () => {
    function makeOthersGroup({ checked = false, text = '' } = {}) {
        const input = { value: text };
        const toggle = { checked };
        const wrap = { hidden: true, querySelector: () => input };
        const group = {
            querySelector(selector) {
                if (selector === '[data-risk-assess-others-toggle]') return toggle;
                if (selector === '[data-risk-assess-others-field]') return wrap;
                return null;
            },
        };
        return { group, toggle, wrap, input };
    }

    it('shows the specify box while Others is ticked and keeps the text', () => {
        const { group, wrap, input } = makeOthersGroup({ checked: true, text: 'Gout' });
        syncOthersField(group);
        assert.equal(wrap.hidden, false);
        assert.equal(input.value, 'Gout');
    });

    it('hides the box and clears the text when Others is unticked', () => {
        const { group, wrap, input } = makeOthersGroup({ checked: false, text: 'Gout' });
        syncOthersField(group);
        assert.equal(wrap.hidden, true);
        assert.equal(input.value, '');
    });

    it('keeps the text on initial restore when hidden', () => {
        const { group, wrap, input } = makeOthersGroup({ checked: false, text: 'Gout' });
        syncOthersField(group, { clearHidden: false });
        assert.equal(wrap.hidden, true);
        assert.equal(input.value, 'Gout');
    });

    it('ignores groups without an Others field', () => {
        assert.doesNotThrow(() => syncOthersField({ querySelector: () => null }));
        assert.doesNotThrow(() => syncOthersField(null));
    });
});

function makeLockableCheckbox({ value, checked = false, none = false, disabled = false }) {
    const attrs = new Map();
    if (none) {
        attrs.set('data-risk-assess-none', '');
    }
    return {
        type: 'checkbox',
        value,
        checked,
        disabled,
        hasAttribute: (name) => attrs.has(name),
        setAttribute: (name, val) => attrs.set(name, val),
        removeAttribute: (name) => attrs.delete(name),
    };
}

describe('syncNoneLock', () => {
    it('locks and unticks every other box while None is ticked', () => {
        const chest = makeLockableCheckbox({ value: 'chest_pain', checked: true });
        const others = makeLockableCheckbox({ value: 'others', checked: true });
        const none = makeLockableCheckbox({ value: 'none', checked: true, none: true });
        const group = makeGroup([chest, others, none]);

        syncNoneLock(group);

        assert.equal(chest.checked, false);
        assert.equal(others.checked, false);
        assert.equal(chest.disabled, true);
        assert.equal(others.disabled, true);
        assert.equal(none.disabled, false);
        assert.equal(chest.hasAttribute('data-none-locked'), true);
    });

    it('unlocks the boxes again when None is unticked', () => {
        const chest = makeLockableCheckbox({ value: 'chest_pain' });
        const others = makeLockableCheckbox({ value: 'others' });
        const none = makeLockableCheckbox({ value: 'none', checked: true, none: true });
        const group = makeGroup([chest, others, none]);

        syncNoneLock(group);
        none.checked = false;
        syncNoneLock(group);

        assert.equal(chest.disabled, false);
        assert.equal(others.disabled, false);
        assert.equal(chest.hasAttribute('data-none-locked'), false);
    });

    it('does nothing while None is not ticked', () => {
        const chest = makeLockableCheckbox({ value: 'chest_pain', checked: true });
        const none = makeLockableCheckbox({ value: 'none', none: true });
        const group = makeGroup([chest, none]);

        syncNoneLock(group);

        assert.equal(chest.checked, true);
        assert.equal(chest.disabled, false);
    });

    it('never re-enables a box that was disabled for another reason (view mode)', () => {
        const chest = makeLockableCheckbox({ value: 'chest_pain', disabled: true });
        const none = makeLockableCheckbox({ value: 'none', none: true, disabled: true });
        const group = makeGroup([chest, none]);

        syncNoneLock(group);
        none.checked = false;
        syncNoneLock(group);

        assert.equal(chest.disabled, true);
        assert.equal(none.disabled, true);
    });

    it('tolerates missing groups', () => {
        assert.doesNotThrow(() => syncNoneLock(null));
        assert.doesNotThrow(() => syncNoneLock({}));
    });
});

describe('formHasData', () => {
    it('is false for empty, blank and derived-only payloads', () => {
        assert.equal(formHasData({}), false);
        assert.equal(formHasData(null), false);
        assert.equal(
            formHasData({
                red_flags: [], past_medical: [], family_history: [],
                tobacco: '', height_cm: '  ', visual_blurred_note: '',
                red_flags_others: ' ', bmi: '22.0', bp_status: 'NORMAL',
            }),
            false
        );
    });

    it('counts ticking None as data', () => {
        assert.equal(formHasData({ red_flags: ['none'] }), true);
    });

    it('counts a single measurement, lifestyle choice, visual box or others text', () => {
        assert.equal(formHasData({ height_cm: '170' }), true);
        assert.equal(formHasData({ systolic: '120' }), true);
        assert.equal(formHasData({ tobacco: 'never' }), true);
        assert.equal(formHasData({ visual_no_screening: '1' }), true);
        assert.equal(formHasData({ visual_blurred_note: 'left eye' }), true);
        assert.equal(formHasData({ family_history_others: 'Asthma' }), true);
    });
});

describe('emptySectionKeys', () => {
    const ALL = ['red_flags', 'past_medical', 'family_history', 'lifestyle', 'physical'];

    it('lists every section for an empty or derived-only payload, in step order', () => {
        assert.deepEqual(emptySectionKeys({}), ALL);
        assert.deepEqual(emptySectionKeys(null), ALL);
        assert.deepEqual(
            emptySectionKeys({ red_flags: [], tobacco: '', height_cm: ' ', bmi: '22.0', bp_status: 'NORMAL', red_flags_others: ' ' }),
            ALL
        );
    });

    it('counts None and Others text as answers', () => {
        assert.deepEqual(emptySectionKeys({ red_flags: ['none'] }), ALL.slice(1));
        assert.deepEqual(emptySectionKeys({ past_medical_others: 'Goiter' }), ['red_flags', 'family_history', 'lifestyle', 'physical']);
    });

    it('detects lifestyle and physical answers', () => {
        assert.equal(emptySectionKeys({ dietary: 'yes' }).includes('lifestyle'), false);
        assert.equal(emptySectionKeys({ waist_cm: '70' }).includes('physical'), false);
        assert.equal(emptySectionKeys({ visual_blurred: '1' }).includes('physical'), false);
        assert.equal(emptySectionKeys({ visual_blurred_note: 'x' }).includes('physical'), false);
    });

    it('returns nothing when all five sections have data', () => {
        assert.deepEqual(
            emptySectionKeys({
                red_flags: ['none'], past_medical: ['none'], family_history: ['none'],
                tobacco: 'never', systolic: '120',
            }),
            []
        );
    });

    it('uses the wizard step titles as labels', () => {
        assert.deepEqual(Object.keys(SECTION_LABELS), ALL);
        assert.equal(SECTION_LABELS.lifestyle, 'Lifestyle & Risk Factor');
    });
});
