<?php

namespace App\Support;

/**
 * Standard wet-signature block printed at the end of every downloadable PDF
 * report (hard-copy submission). Stateless; output is ASCII-only.
 *
 * The user customises the list on the export screen (`signatories[i][...]`
 * query params). Without a valid list the default is a single "Prepared by".
 */
final class PdfSignatureBlock
{
    /** Gap between the end-of-report line and the block. */
    public const TOP_GAP = 24.0;

    /** Maximum number of signatories on one report. */
    public const MAX_SIGNATORIES = 6;

    /** Per-field maximum lengths for user-typed values. */
    public const MAX_LENGTHS = ['label' => 30, 'name' => 60, 'designation' => 60];

    /** Column order of the 3-column grid. */
    public const ALIGNS = ['left', 'center', 'right'];

    private const DEFAULT_LABEL = 'Signed by:';

    private const LABEL_SIZE = 9;

    private const NAME_SIZE = 9;

    private const LINE_STEP = 13.0;

    /** Blank space left for the wet signature. */
    private const SIGN_SPACE = 36.0;

    private const GUTTER = 30.0;

    /** Maximum width of one signer box. */
    private const BOX_W = 230.0;

    /** Column width used to centre the text-only PDF block. */
    private const TEXT_COLS = 34;

    /** Label baseline offset below the row top. */
    private const LABEL_DROP = 9.0;

    /** Vertical gap between two signature rows: one blank line plus the base padding. */
    private const ROW_GAP = 6.0 + self::LINE_STEP;

    /**
     * Signatories to print: the `signatories[i][...]` query list when it holds
     * at least one valid row, otherwise a single "Prepared by" (left).
     *
     * @return list<array{label: string, name: string, designation: string, align: string, same_line: bool}>
     */
    public static function resolve(): array
    {
        return self::fromQuery() ?? [self::defaultPreparedBy()];
    }

    /**
     * Preset signatories (config values, no user fallback) for the export UI.
     *
     * @return array<string, array{label: string, name: string, designation: string}>
     */
    public static function presets(): array
    {
        $out = [];
        foreach (['prepared_by', 'noted_by', 'approved_by'] as $key) {
            $cfg = (array) config('lmlinga.signatories.'.$key, []);
            $out[$key] = [
                'label' => (string) ($cfg['label'] ?? ''),
                'name' => trim((string) ($cfg['name'] ?? '')),
                'designation' => trim((string) ($cfg['designation'] ?? '')),
            ];
        }

        return $out;
    }

    /** @return array{label: string, name: string, designation: string, align: string, same_line: bool} */
    private static function defaultPreparedBy(): array
    {
        $entry = self::presets()['prepared_by'];
        if ($entry['label'] === '') {
            $entry['label'] = 'Prepared by:';
        }

        $user = auth()->user();
        if ($user !== null) {
            if ($entry['name'] === '') {
                $entry['name'] = trim((string) ($user->name ?? ''));
            }
            if ($entry['designation'] === '') {
                $entry['designation'] = StaffRole::label($user->role ?? null);
            }
        }

        return $entry + ['align' => 'left', 'same_line' => false];
    }

    /**
     * @return list<array{label: string, name: string, designation: string, align: string, same_line: bool}>|null
     */
    private static function fromQuery(): ?array
    {
        try {
            $input = app()->bound('request') ? request()->query('signatories') : null;
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($input)) {
            return null;
        }

        $out = [];
        foreach ($input as $key => $row) {
            if (! is_int($key) && ! (is_string($key) && ctype_digit($key))) {
                continue;
            }
            if (! is_array($row)) {
                continue;
            }
            $entry = [];
            foreach (self::MAX_LENGTHS as $field => $max) {
                $entry[$field] = isset($row[$field]) && is_string($row[$field])
                    ? self::sanitize($row[$field], $max)
                    : '';
            }
            if ($entry['label'] === '' && $entry['name'] === '' && $entry['designation'] === '') {
                continue;
            }
            if ($entry['label'] === '') {
                $entry['label'] = self::DEFAULT_LABEL;
            }
            $align = isset($row['align']) && is_string($row['align']) ? strtolower(trim($row['align'])) : '';
            $entry['align'] = in_array($align, self::ALIGNS, true) ? $align : 'left';
            $entry['same_line'] = self::truthy($row['same_line'] ?? null);

            $out[] = $entry;
            if (count($out) >= self::MAX_SIGNATORIES) {
                break;
            }
        }

        return $out === [] ? null : $out;
    }

    private static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'on'], true);
    }

    private static function sanitize(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return trim(mb_substr(trim($value), 0, $max));
    }

    /**
     * Pure layout: turn the list into rows of (column index => entry).
     * same_line joins the previous row when its column is free; otherwise (or
     * when false) the entry starts a new row. Align picks the column.
     *
     * @param  list<array<string, mixed>>  $signatories
     * @return list<array<int, array<string, mixed>>>
     */
    public static function layout(array $signatories): array
    {
        $rows = [];
        $current = [];
        foreach (array_values($signatories) as $sig) {
            $col = max(0, (int) array_search((string) ($sig['align'] ?? 'left'), self::ALIGNS, true));
            if (! empty($sig['same_line']) && $current !== [] && ! isset($current[$col])) {
                $current[$col] = $sig;

                continue;
            }
            if ($current !== []) {
                $rows[] = $current;
            }
            $current = [$col => $sig];
        }
        if ($current !== []) {
            $rows[] = $current;
        }

        return $rows;
    }

    private static function rowHeight(): float
    {
        // label, signing space, name, designation + bottom padding.
        return self::LABEL_DROP + self::SIGN_SPACE + (2 * self::LINE_STEP) + 4.0;
    }

    /**
     * Vertical points the PDF block needs, including the top gap.
     *
     * @param  list<array<string, mixed>>  $signatories
     */
    public static function height(array $signatories): float
    {
        $rows = max(1, count(self::layout($signatories)));

        return self::TOP_GAP + $rows * self::rowHeight() + ($rows - 1) * self::ROW_GAP;
    }

    /**
     * @param  list<array<string, mixed>>  $signatories
     * @param  callable(float, float, float, string, string): string  $text  fn($size, $x, $y, $s, $font)
     * @return list<string>
     */
    public static function commands(float $yTop, float $x0, float $width, array $signatories, callable $text): array
    {
        $boxW = self::boxWidth($width);

        $commands = ['q 0.6 w 0 G'];
        $top = $yTop - self::TOP_GAP;
        foreach (self::layout($signatories) as $row) {
            $labelY = $top - self::LABEL_DROP;
            $nameY = $labelY - self::SIGN_SPACE - self::LINE_STEP;
            $desigY = $nameY - self::LINE_STEP;

            foreach ($row as $col => $sig) {
                $boxX = match ((int) $col) {
                    1 => $x0 + ($width - $boxW) / 2,
                    2 => $x0 + $width - $boxW,
                    default => $x0,
                };
                $center = $boxX + $boxW / 2;

                $label = self::ascii((string) ($sig['label'] ?? ''));
                if ($label !== '') {
                    $commands[] = $text(self::LABEL_SIZE, self::centerX($center, $label, 'F2', self::LABEL_SIZE), $labelY, $label, 'F2');
                }
                $name = strtoupper(self::ascii((string) ($sig['name'] ?? '')));
                if ($name !== '') {
                    $commands[] = $text(self::NAME_SIZE, self::centerX($center, $name, 'F2', self::NAME_SIZE), $nameY, $name, 'F2');
                }
                $designation = self::ascii((string) ($sig['designation'] ?? ''));
                if ($designation !== '') {
                    $commands[] = $text(self::NAME_SIZE, self::centerX($center, $designation, 'F1', self::NAME_SIZE), $desigY, $designation, 'F1');
                }
            }
            $top -= self::rowHeight() + self::ROW_GAP;
        }
        $commands[] = 'Q';

        return $commands;
    }

    /**
     * Plain-text version for text-only PDFs, one signatory after another.
     * Label, NAME and position are centred in a fixed-width column with space
     * padding; align and same_line are ignored.
     *
     * @param  list<array<string, mixed>>  $signatories
     * @return list<string>
     */
    public static function lines(array $signatories): array
    {
        $lines = [''];
        foreach (array_values($signatories) as $sig) {
            $lines[] = self::padCenter(self::ascii((string) ($sig['label'] ?? '')));
            array_push($lines, '', '', '');
            $lines[] = self::padCenter(strtoupper(self::ascii((string) ($sig['name'] ?? ''))));
            $lines[] = self::padCenter(self::ascii((string) ($sig['designation'] ?? '')));
            $lines[] = '';
        }

        return $lines;
    }

    /** Width of one signer box for a given usable width. */
    public static function boxWidth(float $width): float
    {
        return min(self::BOX_W, ($width - (self::GUTTER * 2)) / 3);
    }

    private static function padCenter(string $s): string
    {
        $s = substr($s, 0, self::TEXT_COLS);

        return str_repeat(' ', intdiv(self::TEXT_COLS - strlen($s), 2)).$s;
    }

    private static function centerX(float $center, string $s, string $font, float $size): float
    {
        return max(0.0, $center - self::textWidth($s, $font, $size) / 2);
    }

    /** Rendered width in points of an ASCII string in the Poppins face behind $font (F1 regular, F2 semi-bold). */
    public static function textWidth(string $s, string $font, float $size): float
    {
        $widths = self::glyphWidths($font === 'F2' ? 'F2' : 'F1');
        $em = 0.0;
        foreach (str_split($s) as $ch) {
            $o = ord($ch);
            if ($widths !== null && isset($widths[$o])) {
                $em += $widths[$o];
            } elseif (ctype_upper($ch)) {
                $em += 0.70;
            } elseif (ctype_lower($ch)) {
                $em += 0.58;
            } elseif (ctype_digit($ch)) {
                $em += 0.62;
            } elseif ($ch === ' ') {
                $em += 0.26;
            } else {
                $em += 0.33;
            }
        }

        return $em * $size;
    }

    /**
     * Advance widths (em) for ASCII 32-126 read from the embedded Poppins TTF,
     * parsed once per font file; null when the file cannot be read.
     *
     * @return array<int, float>|null
     */
    private static function glyphWidths(string $font): ?array
    {
        static $cache = [];
        if (array_key_exists($font, $cache)) {
            return $cache[$font];
        }

        return $cache[$font] = self::readGlyphWidths(
            public_path('assets/fonts/'.($font === 'F2' ? 'Poppins-SemiBold.ttf' : 'Poppins-Regular.ttf'))
        );
    }

    /** @return array<int, float>|null */
    private static function readGlyphWidths(string $path): ?array
    {
        try {
            $data = is_file($path) ? @file_get_contents($path) : false;
            if (! is_string($data) || strlen($data) < 100) {
                return null;
            }
            $u16 = static function (int $o) use ($data): int {
                $c = substr($data, $o, 2);

                return strlen($c) < 2 ? 0 : unpack('n', $c)[1];
            };
            $u32 = static function (int $o) use ($data): int {
                $c = substr($data, $o, 4);

                return strlen($c) < 4 ? 0 : unpack('N', $c)[1];
            };
            $i16 = static fn (int $o): int => ($v = $u16($o)) >= 0x8000 ? $v - 0x10000 : $v;

            $tables = [];
            for ($i = 0, $n = $u16(4); $i < $n; $i++) {
                $tables[substr($data, 12 + $i * 16, 4)] = $u32(12 + $i * 16 + 8);
            }
            if (! isset($tables['head'], $tables['hhea'], $tables['hmtx'], $tables['cmap'])) {
                return null;
            }
            $upm = $u16($tables['head'] + 18);
            $hMetrics = $u16($tables['hhea'] + 34);
            if ($upm < 1 || $hMetrics < 1) {
                return null;
            }

            $base = $tables['cmap'];
            $sub = null;
            for ($i = 0, $n = $u16($base + 2); $i < $n; $i++) {
                $rec = $base + 4 + $i * 8;
                $platform = $u16($rec);
                $encoding = $u16($rec + 2);
                if (($platform === 3 && $encoding === 1) || $platform === 0) {
                    $sub = $base + $u32($rec + 4);
                    break;
                }
            }
            if ($sub === null || $u16($sub) !== 4) {
                return null;
            }
            $segCount = intdiv($u16($sub + 6), 2);
            $endC = $sub + 14;
            $startC = $endC + 2 * $segCount + 2;
            $delta = $startC + 2 * $segCount;
            $range = $delta + 2 * $segCount;

            $out = [];
            for ($code = 32; $code <= 126; $code++) {
                $glyph = 0;
                for ($seg = 0; $seg < $segCount; $seg++) {
                    if ($code < $u16($startC + 2 * $seg) || $code > $u16($endC + 2 * $seg)) {
                        continue;
                    }
                    $ro = $u16($range + 2 * $seg);
                    if ($ro === 0) {
                        $glyph = ($code + $i16($delta + 2 * $seg)) & 0xFFFF;
                    } else {
                        $gi = $u16($range + 2 * $seg + $ro + 2 * ($code - $u16($startC + 2 * $seg)));
                        $glyph = $gi === 0 ? 0 : (($gi + $i16($delta + 2 * $seg)) & 0xFFFF);
                    }
                    break;
                }
                $idx = min($glyph, $hMetrics - 1);
                $out[$code] = $u16($tables['hmtx'] + $idx * 4) / $upm;
            }

            return $out;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function ascii(string $value): string
    {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $safe = $converted !== false ? $converted : $value;

        return trim(preg_replace('/[^\x20-\x7E]+/', '', $safe) ?? '');
    }
}
