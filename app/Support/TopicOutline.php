<?php

namespace App\Support;

/**
 * Turns one whole health document (plain text, as stored in resources/health_docs_v2)
 * into a clear hierarchy: title -> short intro -> sections (heading + points).
 *
 * Nothing is rewritten or dropped: every line of the document ends up as the intro,
 * a heading or a point, word for word. Documents without detectable headings come
 * back as one section with an empty heading.
 *
 * @phpstan-type Section array{heading: string, points: list<string>}
 * @phpstan-type Outline array{title: string, intro: string, sections: list<Section>}
 */
class TopicOutline
{
    /**
     * @return array{title: string, intro: string, sections: list<array{heading: string, points: list<string>}>}
     */
    public static function fromText(string $text, ?string $fallbackTitle = null): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = [];
        foreach (explode("\n", $text) as $raw) {
            $lines[] = trim($raw);
        }
        // Non-empty lines only: headings are told apart by their shape, not by blank lines.
        $lines = array_values(array_filter($lines, fn (string $l) => $l !== ''));

        $title = '';
        $start = 0;
        if ($lines !== [] && count($lines) > 1 && self::looksLikeHeading($lines[0]) && !self::isBullet($lines[0])) {
            $title = self::cleanTitle($lines[0]);
            $start = 1;
        }
        if ($title === '' && $fallbackTitle !== null) {
            $title = trim($fallbackTitle);
        }

        $introParts = [];
        $sections = [];
        $current = null; // index into $sections, or null while still before the first heading
        $leading = [];   // bullets that come before the first heading

        $count = count($lines);
        for ($i = $start; $i < $count; $i++) {
            $line = $lines[$i];
            $next = $lines[$i + 1] ?? null;

            if (!self::isBullet($line) && self::startsSection($line, $next, $current, $sections)) {
                $heading = self::cleanHeading($line);
                // A heading directly followed by another heading is its group title ("Prevention: 1. Search ...").
                if ($current !== null && $sections[$current]['points'] === [] && $sections[$current]['heading'] !== '') {
                    $heading = $sections[$current]['heading'] . ': ' . $heading;
                    array_pop($sections);
                }
                $sections[] = ['heading' => $heading, 'points' => []];
                $current = count($sections) - 1;
                continue;
            }

            $point = self::isBullet($line) ? self::stripBullet($line) : $line;

            if ($current === null) {
                if (self::isBullet($line)) {
                    $leading[] = $point;
                } elseif ($leading === []) {
                    $introParts[] = $point;
                } else {
                    $leading[] = $point;
                }
                continue;
            }

            $sections[$current]['points'][] = $point;
        }

        if ($leading !== []) {
            array_unshift($sections, ['heading' => '', 'points' => $leading]);
        }

        // A heading with nothing under it carries no information: keep it as a point of the
        // section before it so no word of the document is lost.
        $clean = [];
        foreach ($sections as $section) {
            if ($section['points'] === []) {
                if ($clean !== []) {
                    $clean[count($clean) - 1]['points'][] = $section['heading'];
                } elseif ($section['heading'] !== '') {
                    $introParts[] = $section['heading'];
                }
                continue;
            }
            $clean[] = $section;
        }

        return [
            'title' => $title,
            'intro' => trim(implode(' ', $introParts)),
            'sections' => $clean,
        ];
    }

    /**
     * Every point of every section, flat (for the older "points" field and plain-text history).
     *
     * @param  list<array{heading: string, points: list<string>}>  $sections
     * @return list<string>
     */
    public static function flatPoints(array $sections): array
    {
        $points = [];
        foreach ($sections as $section) {
            foreach ($section['points'] ?? [] as $point) {
                $points[] = $point;
            }
        }

        return $points;
    }

    /**
     * Plain-text rendering (saved chat history): intro, then each heading with its bullet lines.
     *
     * @param  list<array{heading: string, points: list<string>}>  $sections
     */
    public static function toPlainText(string $intro, array $sections): string
    {
        $blocks = [];
        if (trim($intro) !== '') {
            $blocks[] = trim($intro);
        }
        foreach ($sections as $section) {
            $lines = [];
            if (trim((string) ($section['heading'] ?? '')) !== '') {
                $lines[] = trim((string) $section['heading']);
            }
            foreach ($section['points'] ?? [] as $point) {
                $lines[] = '• ' . trim((string) $point);
            }
            if ($lines !== []) {
                $blocks[] = implode("\n", $lines);
            }
        }

        return implode("\n\n", $blocks);
    }

    /**
     * Cleans sections from any source (an LLM): drops empty ones, trims text.
     *
     * @param  mixed  $sections
     * @return list<array{heading: string, points: list<string>}>
     */
    public static function normalizeSections($sections): array
    {
        if (!is_array($sections)) {
            return [];
        }

        $out = [];
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $heading = trim(trim((string) ($section['heading'] ?? $section['title'] ?? '')), " \t:");
            $rawPoints = $section['points'] ?? $section['items'] ?? [];
            if (is_string($rawPoints)) {
                $rawPoints = [$rawPoints];
            }
            $points = [];
            foreach ((array) $rawPoints as $point) {
                if (!is_scalar($point)) {
                    continue;
                }
                $point = trim((string) $point);
                if ($point !== '') {
                    $points[] = $point;
                }
            }
            if ($points === []) {
                continue;
            }
            $out[] = ['heading' => $heading, 'points' => $points];
        }

        return $out;
    }

    private static function isBullet(string $line): bool
    {
        return preg_match('/^(?:[-*\x{2022}\x{2013}\x{2014}])\s+\S/u', $line) === 1;
    }

    private static function stripBullet(string $line): string
    {
        return trim((string) preg_replace('/^(?:[-*\x{2022}\x{2013}\x{2014}])\s+/u', '', $line));
    }

    /** Short, no sentence ending: the shape of a title or heading line. */
    private static function looksLikeHeading(string $line): bool
    {
        $plain = rtrim($line, ': ');
        if ($plain === '' || mb_strlen($line) > 80) {
            return false;
        }
        if (preg_match('/[.!;,]$/u', $plain) === 1) {
            return false;
        }
        $words = preg_split('/\s+/u', $plain) ?: [];
        if (count($words) > 12) {
            return false;
        }
        // One short word is far more often a list item ("Lata") than a heading.
        if (count($words) === 1 && mb_strlen($plain) < 5) {
            return false;
        }
        // A question line is a heading only when it is short ("Ono ana Dengue?").
        if (str_ends_with($plain, '?') && count($words) > 8) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<array{heading: string, points: list<string>}>  $sections
     */
    private static function startsSection(string $line, ?string $next, ?int $current, array $sections): bool
    {
        if ($next === null || !self::looksLikeHeading($line)) {
            return false;
        }

        // "Ana mga sinyales pwedeng:" right under a heading is a lead-in to the list, not a new heading.
        if (str_ends_with($line, ':') && $current !== null && $sections[$current]['points'] === []) {
            return false;
        }

        // "1. Search and Destroy" is a heading only when a list follows it.
        if (preg_match('/^\d+[.)]\s+/u', $line) === 1 && !self::isBullet($next)) {
            return false;
        }

        return true;
    }

    private static function cleanHeading(string $line): string
    {
        return trim(rtrim(trim($line), ':'));
    }

    private static function cleanTitle(string $line): string
    {
        $title = trim(rtrim(trim($line), ':'));
        $title = trim((string) preg_replace('/^(pangunahing paksa|main topic)\s*:\s*/iu', '', $title));
        if ($title !== '' && $title === mb_strtoupper($title) && preg_match('/\p{L}/u', $title) === 1) {
            $title = mb_convert_case(mb_strtolower($title), MB_CASE_TITLE, 'UTF-8');
        }

        return $title;
    }
}
