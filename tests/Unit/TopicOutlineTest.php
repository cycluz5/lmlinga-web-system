<?php

namespace Tests\Unit;

use App\Support\TopicOutline;
use PHPUnit\Framework\TestCase;

class TopicOutlineTest extends TestCase
{
    public function test_title_intro_and_headed_sections(): void
    {
        $outline = TopicOutline::fromText("Tetanus\nIt is a serious illness.\n\nSymptoms\n- Fever\n- Cramps\n\nPrevention\nGet vaccinated.\n");

        $this->assertSame('Tetanus', $outline['title']);
        $this->assertSame('It is a serious illness.', $outline['intro']);
        $this->assertSame([
            ['heading' => 'Symptoms', 'points' => ['Fever', 'Cramps']],
            ['heading' => 'Prevention', 'points' => ['Get vaccinated.']],
        ], $outline['sections']);
    }

    public function test_a_heading_with_a_colon_and_question_headings(): void
    {
        $outline = TopicOutline::fromText("HOW TO PREVENT DENGUE\nExplanation:\nAn acute infection.\nCause:\nThe Aedes mosquito.\nWhat is dengue?\nAn illness.");

        $this->assertSame('How To Prevent Dengue', $outline['title']);
        $this->assertSame('', $outline['intro']);
        $this->assertSame(['Explanation', 'Cause', 'What is dengue?'], array_column($outline['sections'], 'heading'));
    }

    public function test_a_lead_in_line_under_a_heading_is_a_point_not_a_heading(): void
    {
        $outline = TopicOutline::fromText("Topic\nSigns\nThe signs can be:\n- Fever\n- Cough\n");

        $this->assertCount(1, $outline['sections']);
        $this->assertSame(['The signs can be:', 'Fever', 'Cough'], $outline['sections'][0]['points']);
    }

    public function test_numbered_headings_need_a_list_under_them(): void
    {
        $outline = TopicOutline::fromText("Topic\nThe 4S\n1. Search and Destroy\n- Cover drums\n2. Self Protection\n- Wear long sleeves\n");

        $this->assertSame(['The 4S: 1. Search and Destroy', '2. Self Protection'], array_column($outline['sections'], 'heading'));
    }

    public function test_a_document_without_headings_is_one_section_and_nothing_is_lost(): void
    {
        $text = "Plain note about water.\n- Boil it.\n- Store it closed.";
        $outline = TopicOutline::fromText($text, 'Water');

        $this->assertSame('Water', $outline['title']);
        $this->assertSame('Plain note about water.', $outline['intro']);
        $this->assertSame([['heading' => '', 'points' => ['Boil it.', 'Store it closed.']]], $outline['sections']);
    }

    public function test_an_empty_text_gives_an_empty_outline(): void
    {
        $this->assertSame(['title' => '', 'intro' => '', 'sections' => []], TopicOutline::fromText("  \n\n"));
    }

    public function test_the_title_prefix_of_tagalog_documents_is_dropped(): void
    {
        $this->assertSame('Tigdas (Measles)', TopicOutline::fromText("PANGUNAHING PAKSA: TIGDAS (MEASLES)\n\nPaggamot\nUminom ng tubig.")['title']);
    }

    public function test_every_line_of_the_real_documents_is_kept(): void
    {
        $checked = 0;
        foreach (glob(dirname(__DIR__, 2) . '/resources/health_docs_v2/*/*/*.txt') ?: [] as $path) {
            $text = (string) file_get_contents($path);
            $outline = TopicOutline::fromText($text);
            $kept = $outline['title'] . ' ' . $outline['intro'];
            foreach ($outline['sections'] as $section) {
                $kept .= ' ' . $section['heading'] . ' ' . implode(' ', $section['points']);
            }
            $kept = mb_strtolower((string) preg_replace('/\s+/u', ' ', $kept));

            foreach (preg_split('/\R/u', $text) ?: [] as $line) {
                $line = trim(preg_replace('/^[-*\x{2022}\x{2013}\x{2014}]\s+/u', '', trim($line)) ?? '');
                $line = mb_strtolower(rtrim($line, ': '));
                if (mb_strlen($line) < 6 || preg_match('/^(pangunahing paksa|main topic)/u', $line) === 1) {
                    continue;
                }
                $this->assertStringContainsString(
                    (string) preg_replace('/\s+/u', ' ', $line),
                    $kept,
                    basename($path) . ': a line was lost'
                );
                $checked++;
            }
        }
        $this->assertGreaterThan(1000, $checked);
    }

    public function test_helpers_for_flat_points_plain_text_and_llm_sections(): void
    {
        $sections = [['heading' => 'A', 'points' => ['a1', 'a2']], ['heading' => '', 'points' => ['b1']]];

        $this->assertSame(['a1', 'a2', 'b1'], TopicOutline::flatPoints($sections));
        $this->assertSame("Intro\n\nA\n• a1\n• a2\n\n• b1", TopicOutline::toPlainText('Intro', $sections));

        $this->assertSame(
            [['heading' => 'Signs', 'points' => ['Fever']], ['heading' => 'Lone', 'points' => ['x']]],
            TopicOutline::normalizeSections([
                ['heading' => ' Signs: ', 'points' => [' Fever ', '', null]],
                ['heading' => 'Empty', 'points' => []],
                'junk',
                ['title' => 'Lone', 'items' => 'x'],
            ])
        );
        $this->assertSame([], TopicOutline::normalizeSections('nope'));
    }
}
