<?php

namespace Tests\Unit;

use App\Support\PdfSignatureBlock;
use App\Support\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdfSignatureBlockTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<int|string, mixed> $query */
    private function withSignatories(array $query): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create('/export', 'GET', ['signatories' => $query]));
    }

    private static function sig(string $align = 'left', bool $sameLine = false, string $label = 'L'): array
    {
        return ['label' => $label, 'name' => 'N', 'designation' => 'D', 'align' => $align, 'same_line' => $sameLine];
    }

    public function test_default_is_single_prepared_by_left(): void
    {
        config(['lmlinga.signatories.prepared_by.name' => '', 'lmlinga.signatories.prepared_by.designation' => '']);
        $user = $this->actingAsStaff(StaffRole::BHW, ['name' => 'Acting Person']);

        $resolved = PdfSignatureBlock::resolve();

        $this->assertCount(1, $resolved);
        $this->assertSame('Prepared by:', $resolved[0]['label']);
        $this->assertSame($user->name, $resolved[0]['name']);
        $this->assertSame('BHW', $resolved[0]['designation']);
        $this->assertSame('left', $resolved[0]['align']);
        $this->assertFalse($resolved[0]['same_line']);
    }

    public function test_prepared_by_config_wins_over_user(): void
    {
        config(['lmlinga.signatories.prepared_by.name' => 'Config Person']);
        $this->actingAsStaff(StaffRole::BHW);

        $this->assertSame('Config Person', PdfSignatureBlock::resolve()[0]['name']);
    }

    public function test_presets_expose_the_three_configured_signatories(): void
    {
        config([
            'lmlinga.signatories.noted_by.name' => 'Test Noted Person',
            'lmlinga.signatories.noted_by.designation' => 'Test Designation',
        ]);

        $presets = PdfSignatureBlock::presets();

        $this->assertSame(['prepared_by', 'noted_by', 'approved_by'], array_keys($presets));
        $this->assertSame('Test Noted Person', $presets['noted_by']['name']);
        $this->assertSame('Test Designation', $presets['noted_by']['designation']);
        $this->assertSame('Approved by:', $presets['approved_by']['label']);
    }

    public function test_query_list_replaces_defaults_entirely(): void
    {
        $this->withSignatories([
            ['label' => 'Noted by:', 'name' => 'Jane  Doe', 'designation' => 'Captain', 'align' => 'right', 'same_line' => '1'],
            ['label' => 'Reviewed by:'],
        ]);

        $sig = PdfSignatureBlock::resolve();

        $this->assertCount(2, $sig);
        $this->assertSame('Noted by:', $sig[0]['label']);
        $this->assertSame('Jane Doe', $sig[0]['name']);
        $this->assertSame('right', $sig[0]['align']);
        $this->assertTrue($sig[0]['same_line']);
        $this->assertSame('', $sig[1]['name']);
        $this->assertSame('left', $sig[1]['align']);
        $this->assertFalse($sig[1]['same_line']);
    }

    public function test_align_and_same_line_parsing(): void
    {
        $this->withSignatories([
            ['label' => 'A', 'align' => 'bogus', 'same_line' => '0'],
            ['label' => 'B', 'align' => 'center', 'same_line' => 'on'],
            ['label' => 'C', 'align' => ['x'], 'same_line' => 'true'],
            ['label' => 'D', 'same_line' => 'yes'],
        ]);

        $sig = PdfSignatureBlock::resolve();

        $this->assertSame(['left', 'center', 'left', 'left'], array_column($sig, 'align'));
        $this->assertSame([false, true, true, false], array_column($sig, 'same_line'));
    }

    public function test_lengths_capped_control_chars_stripped_and_empty_label_falls_back(): void
    {
        $this->withSignatories([
            ['label' => str_repeat('L', 50), 'name' => str_repeat('N', 90), 'designation' => str_repeat('D', 90)],
            ['label' => '', 'name' => "A\x00B\nC"],
        ]);

        $sig = PdfSignatureBlock::resolve();

        $this->assertSame(30, strlen($sig[0]['label']));
        $this->assertSame(60, strlen($sig[0]['name']));
        $this->assertSame(60, strlen($sig[0]['designation']));
        $this->assertSame('Signed by:', $sig[1]['label']);
        $this->assertSame('A B C', $sig[1]['name']);
    }

    public function test_max_six_and_empty_or_invalid_rows_dropped(): void
    {
        $rows = ['junk', ['label' => '', 'name' => '', 'designation' => '']];
        for ($i = 0; $i < 9; $i++) {
            $rows[] = ['label' => "Row $i"];
        }
        $this->withSignatories($rows);

        $sig = PdfSignatureBlock::resolve();

        $this->assertCount(6, $sig);
        $this->assertSame('Row 0', $sig[0]['label']);
    }

    public function test_query_with_no_valid_rows_uses_defaults(): void
    {
        $this->withSignatories([['label' => ''], 'x']);

        $sig = PdfSignatureBlock::resolve();

        $this->assertCount(1, $sig);
        $this->assertSame('Prepared by:', $sig[0]['label']);
    }

    public function test_layout_same_line_joins_and_collision_starts_new_row(): void
    {
        $rows = PdfSignatureBlock::layout([
            self::sig('left'),
            self::sig('right', true),
            self::sig('right', true),   // column taken -> new row
            self::sig('center', true),  // joins the row started above
            self::sig('center', false), // new row
        ]);

        $this->assertCount(3, $rows);
        $this->assertSame([0, 2], array_keys($rows[0]));
        $this->assertSame([2, 1], array_keys($rows[1]));
        $this->assertSame([1], array_keys($rows[2]));
    }

    public function test_lone_signatory_sits_in_chosen_column_and_first_same_line_is_ignored(): void
    {
        $rows = PdfSignatureBlock::layout([self::sig('center', true)]);

        $this->assertSame([[1 => self::sig('center', true)]], $rows);
    }

    public function test_height_grows_with_rows(): void
    {
        $one = PdfSignatureBlock::height([self::sig()]);
        $two = PdfSignatureBlock::height([self::sig(), self::sig()]);
        $joined = PdfSignatureBlock::height([self::sig(), self::sig('right', true)]);

        $this->assertGreaterThan(PdfSignatureBlock::TOP_GAP, $one);
        $this->assertGreaterThan($one, $two);
        $this->assertSame($one, $joined);
    }

    public function test_commands_draw_each_label_with_no_rules(): void
    {
        $text = static fn (float $size, float $x, float $y, string $s, string $font = 'F1'): string => "T[$s]@$x,$y";
        $commands = PdfSignatureBlock::commands(300.0, 40.0, 900.0, [
            self::sig('left', false, 'Prepared by:'),
            self::sig('right', true, 'Noted by:'),
            self::sig('left', false, 'Reviewed by:'),
        ], $text);
        $joined = implode("\n", $commands);

        foreach (['Prepared by:', 'Noted by:', 'Reviewed by:'] as $label) {
            $this->assertSame(1, substr_count($joined, "T[$label]"));
        }
        $this->assertSame(0, preg_match_all('/ l S$/m', $joined));
        $this->assertStringNotContainsString('Date signed:', $joined);
    }

    public function test_lines_are_centered_uppercase_and_keep_order(): void
    {
        $lines = PdfSignatureBlock::lines([
            ['label' => 'First:', 'name' => 'Ann Lee', 'designation' => 'Nurse', 'align' => 'left', 'same_line' => false],
            self::sig('center', true, 'Second:'),
            self::sig('right', false, 'Third:'),
        ]);

        $this->assertSame('', $lines[0]);
        $this->assertContains(str_repeat(' ', intdiv(34 - 6, 2)).'First:', $lines);
        $this->assertContains(str_repeat(' ', intdiv(34 - 7, 2)).'ANN LEE', $lines);
        $this->assertContains(str_repeat(' ', intdiv(34 - 5, 2)).'Nurse', $lines);
        $this->assertContains(str_repeat(' ', intdiv(34 - 7, 2)).'Second:', $lines);
        $this->assertContains(str_repeat(' ', intdiv(34 - 6, 2)).'Third:', $lines);
        $this->assertLessThan(
            array_search(str_repeat(' ', 14).'Third:', $lines),
            array_search(str_repeat(' ', 14).'First:', $lines)
        );
    }

    /** @return array<int, array{string, float, float, string, string}> */
    private function capture(float $width, array $sigs): array
    {
        $calls = [];
        $text = static function (float $size, float $x, float $y, string $s, string $font) use (&$calls): string {
            $calls[] = [$s, $x, $y, $font, $size];

            return 'T';
        };
        PdfSignatureBlock::commands(300.0, 40.0, $width, $sigs, $text);

        return $calls;
    }

    public function test_commands_print_name_uppercase_bold_and_keep_label_and_position_case(): void
    {
        $calls = $this->capture(500.0, [
            ['label' => 'Prepared by:', 'name' => 'Ana Reyes', 'designation' => 'Midwife', 'align' => 'left', 'same_line' => false],
        ]);

        $byText = array_column($calls, 3, 0);
        $this->assertSame('F2', $byText['Prepared by:']);
        $this->assertSame('F2', $byText['ANA REYES']);
        $this->assertSame('F1', $byText['Midwife']);
        $this->assertArrayNotHasKey('Ana Reyes', $byText);
    }

    public function test_box_position_follows_alignment_and_text_shares_one_center(): void
    {
        $x0 = 40.0;
        $width = 700.0;
        $boxW = min(230.0, ($width - 60.0) / 3);
        $expected = ['left' => $x0, 'center' => $x0 + ($width - $boxW) / 2, 'right' => $x0 + $width - $boxW];

        foreach ($expected as $align => $boxX) {
            $calls = $this->capture($width, [
                ['label' => 'Noted by:', 'name' => 'Juan dela Cruz', 'designation' => 'Municipal Health Officer', 'align' => $align, 'same_line' => false],
            ]);
            $this->assertCount(3, $calls);
            $center = $boxX + $boxW / 2;
            foreach ($calls as [$s, $x, , $font, $size]) {
                $mid = $x + PdfSignatureBlock::textWidth($s, $font, $size) / 2;
                $this->assertEqualsWithDelta($center, $mid, 0.001, "$align: '$s' off the box axis");
            }
        }
    }

    public function test_same_line_signers_do_not_overlap_and_share_baselines(): void
    {
        $calls = $this->capture(700.0, [
            self::sig('left', false, 'A:'),
            self::sig('center', true, 'B:'),
            self::sig('right', true, 'C:'),
        ]);

        $this->assertCount(9, $calls);
        $this->assertSame(1, count(array_unique(array_column(array_filter($calls, fn ($c) => in_array($c[0], ['A:', 'B:', 'C:'], true)), 2))));
    }

    public function test_text_width_measures_capitals_wider_than_lowercase(): void
    {
        $this->assertGreaterThan(
            PdfSignatureBlock::textWidth('anna', 'F2', 9.0),
            PdfSignatureBlock::textWidth('ANNA', 'F2', 9.0)
        );
        $this->assertGreaterThan(0.0, PdfSignatureBlock::textWidth('Hello', 'F1', 9.0));
    }
}
