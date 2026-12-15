import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import {
    greetingFor,
    normalizeSections,
    renderSectionsHtml,
    starterQuestionsFor,
} from '../../resources/js/pages/chatbot-answer-helpers.js';

const starters = JSON.parse(readFileSync('resources/ml/chatbot_starter_questions.json', 'utf8'));

describe('chatbot answer sections', () => {
    it('renders a heading and a bullet list per section', () => {
        const html = renderSectionsHtml([{ heading: 'Symptoms', points: ['Fever', 'Rash'] }]);
        assert.match(html, /<h4 class="lml-chatbot-main__bubble-section-title">Symptoms<\/h4>/);
        assert.match(html, /<li>Fever<\/li><li>Rash<\/li>/);
    });

    it('skips the heading element when the heading is empty', () => {
        const html = renderSectionsHtml([{ heading: '', points: ['Wash hands'] }]);
        assert.doesNotMatch(html, /<h4/);
        assert.match(html, /<li>Wash hands<\/li>/);
    });

    it('escapes the heading and uses the formatter for points', () => {
        const html = renderSectionsHtml(
            [{ heading: '<b>x</b>', points: ['a'] }],
            (text) => `[${text}]`
        );
        assert.match(html, /&lt;b&gt;x&lt;\/b&gt;/);
        assert.match(html, /<li>\[a\]<\/li>/);
    });

    it('drops empty sections and tolerates bad input', () => {
        assert.deepEqual(normalizeSections(null), []);
        assert.deepEqual(normalizeSections([{ heading: 'A', points: [] }, { heading: 'B', points: [' ', 'x'] }]), [
            { heading: 'B', points: ['x'] },
        ]);
        assert.equal(renderSectionsHtml([]), '');
    });
});

describe('chatbot starter questions', () => {
    it('picks the list for the language and falls back to English', () => {
        assert.deepEqual(starterQuestionsFor({ questions: { en: ['a'], tl: ['b'] } }, 'tl'), ['b']);
        assert.deepEqual(starterQuestionsFor({ questions: { en: ['a'] } }, 'bcl'), ['a']);
        assert.deepEqual(starterQuestionsFor(null, 'en'), []);
    });

    it('the shipped file has usable questions and greetings for en, tl and bcl', () => {
        for (const code of ['en', 'tl', 'bcl']) {
            assert.ok(starterQuestionsFor(starters, code).length >= 5, code);
            assert.notEqual(greetingFor(starters, code), '', code);
        }
        assert.notEqual(greetingFor(starters, 'bcl'), greetingFor(starters, 'en'));
    });
});
