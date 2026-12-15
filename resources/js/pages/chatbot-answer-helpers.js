/**
 * Pure helpers for the resident chatbot page (no DOM access, so they can be unit tested).
 */

export function escapeHtmlText(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/** Keep only usable sections: an array of { heading: string, points: string[] } with at least one point. */
export function normalizeSections(sections) {
    if (!Array.isArray(sections)) {
        return [];
    }

    return sections
        .map((section) => ({
            heading: typeof section?.heading === 'string' ? section.heading.trim() : '',
            points: Array.isArray(section?.points)
                ? section.points.map((point) => String(point ?? '').trim()).filter(Boolean)
                : [],
        }))
        .filter((section) => section.points.length > 0);
}

/**
 * HTML for the sections of an answer. `format` escapes and styles one text (renderInlineFormatting in the page).
 * An empty heading produces no heading element.
 */
export function renderSectionsHtml(sections, format = escapeHtmlText) {
    return normalizeSections(sections)
        .map((section) => {
            const heading = section.heading !== ''
                ? `<h4 class="lml-chatbot-main__bubble-section-title">${escapeHtmlText(section.heading)}</h4>`
                : '';
            const items = section.points.map((point) => `<li>${format(point)}</li>`).join('');

            return `<div class="lml-chatbot-main__bubble-section">${heading}<ul class="lml-chatbot-main__bubble-list">${items}</ul></div>`;
        })
        .join('');
}

/** Starter questions for a language code (en, tl, bcl); falls back to English. Never returns empty strings. */
export function starterQuestionsFor(data, languageCode) {
    const questions = data?.questions ?? {};
    const list = Array.isArray(questions[languageCode]) ? questions[languageCode] : questions.en;

    return (Array.isArray(list) ? list : [])
        .map((question) => String(question ?? '').trim())
        .filter(Boolean);
}

/** First assistant bubble text for a language code; falls back to English. */
export function greetingFor(data, languageCode) {
    const greeting = data?.greeting ?? {};
    const text = typeof greeting[languageCode] === 'string' && greeting[languageCode].trim() !== ''
        ? greeting[languageCode]
        : greeting.en;

    return typeof text === 'string' ? text : '';
}
