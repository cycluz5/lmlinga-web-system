<?php

namespace Tests\Feature;

use App\Models\HealthChunk;
use App\Services\RagService;
use App\Support\TopicOutline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A health question gets the WHOLE verified topic, organised as title / intro / sections, in every language:
 *  - Bikol: the document word for word (no model call);
 *  - English / Tagalog: the model receives the full document as CONTEXT (no section cut), answers with
 *    {title, answer, sections}; when its JSON is broken or truncated, the document's own outline is used.
 */
class FullTopicAnswerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ollama.api_key' => 'test-key']);

        $root = resource_path('health_docs_v2');
        foreach (['bcl', 'en', 'tl'] as $language) {
            foreach (glob("{$root}/{$language}/*/*.txt") ?: [] as $path) {
                HealthChunk::create([
                    'language' => $language,
                    'category' => basename(dirname($path)),
                    'source_file' => basename($path),
                    'chunk_index' => 0,
                    'content' => (string) file_get_contents($path),
                    'embedding' => [0.0],
                ]);
            }
        }
    }

    protected function tearDown(): void
    {
        set_time_limit(0);
        parent::tearDown();
    }

    private function fakeModel(string|array|null $content, int $status = 200): void
    {
        Http::fake([
            '*api/embeddings' => Http::response(['embedding' => [0.0]]),
            '*api/chat' => Http::response(
                $content === null ? 'error' : ['message' => ['content' => is_array($content) ? json_encode($content) : $content]],
                $status
            ),
        ]);
    }

    private function doc(string $language, string $file): string
    {
        return trim((string) file_get_contents((glob(resource_path("health_docs_v2/{$language}/*/{$file}")) ?: [])[0]));
    }

    /** @return list<string> */
    private function headings(array $result): array
    {
        return array_column($result['sections'], 'heading');
    }

    private function assertSectionShape(array $result): void
    {
        $this->assertNotEmpty($result['sections']);
        foreach ($result['sections'] as $section) {
            $this->assertSame(['heading', 'points'], array_keys($section));
            $this->assertNotEmpty($section['points']);
        }
        $this->assertSame(TopicOutline::flatPoints($result['sections']), $result['points']);
    }

    // ------------------------------------------------------------------ Bikol

    public function test_bikol_returns_every_section_of_the_topic_document_without_a_model_call(): void
    {
        Http::fake(['*' => Http::response(['embedding' => [0.0]])]);

        $result = app(RagService::class)->ask('Ono ana dengue?', 'bcl');

        $this->assertSame(['dengue.txt'], $result['sources']);
        $this->assertSectionShape($result);
        $this->assertSame('Verified health information', $result['answered_by']);

        $expected = TopicOutline::fromText($this->doc('bcl', 'dengue.txt'));
        $this->assertSame($expected['sections'], $result['sections']);
        $this->assertSame($expected['intro'], $result['answer']);
        $this->assertContains('PAGBULONG', $this->headings($result));
        $this->assertContains('Mahalagang paalala', $this->headings($result));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/api/chat'));
    }

    public function test_bikol_a_section_question_still_returns_the_whole_topic(): void
    {
        Http::fake(['*' => Http::response(['embedding' => [0.0]])]);

        $short = app(RagService::class)->ask('Ono ana mga sinyales kana dengue?', 'bcl');
        $whole = app(RagService::class)->ask('Ono ana dengue?', 'bcl');

        $this->assertSame($whole['sections'], $short['sections']);
    }

    // ------------------------------------------------------------------ English

    public function test_english_sends_the_full_document_as_context_and_uses_the_model_sections(): void
    {
        $this->fakeModel([
            'title' => 'Dengue',
            'answer' => '**Dengue** is spread by the Aedes mosquito.',
            'sections' => [
                ['heading' => 'Symptoms', 'points' => ['Fever lasting 2-7 days']],
                ['heading' => 'Prevention', 'points' => ['Search and destroy']],
            ],
        ]);

        $result = app(RagService::class)->ask('What is dengue?', 'en');

        $this->assertSame(['dengue.txt'], $result['sources']);
        $this->assertSame('**Dengue** is spread by the Aedes mosquito.', $result['answer']);
        $this->assertSame(['Symptoms', 'Prevention'], $this->headings($result));
        $this->assertSame(['Fever lasting 2-7 days', 'Search and destroy'], $result['points']);
        $this->assertSectionShape($result);

        Http::assertSent(function (Request $r): bool {
            if (! str_contains($r->url(), '/api/chat')) {
                return false;
            }
            $messages = $r['messages']; $user = end($messages)['content'];

            // not only the "what is it" section: symptoms, treatment, prevention and the closing reminder are all in
            foreach (['Mode of Transmission', 'Black stools', 'Search and Destroy', 'Important Reminder'] as $needle) {
                if (! str_contains($user, $needle)) {
                    return false;
                }
            }

            return $r['options']['num_predict'] === 1500
                && str_contains($r['messages'][0]['content'], 'sections')
                && ! str_contains($r['messages'][0]['content'], 'Answer only what the resident actually asked');
        });
    }

    public function test_english_falls_back_to_the_document_outline_when_the_model_json_is_truncated(): void
    {
        $this->fakeModel('{"title": "Dengue", "answer": "Dengue is spread by", "sections": [{"heading": "Symp');

        $result = app(RagService::class)->ask('What is dengue?', 'en');

        $expected = TopicOutline::fromText($this->doc('en', 'dengue.txt'));
        $this->assertSame($expected['sections'], $result['sections']);
        $this->assertContains('Symptoms', $this->headings($result));
        $this->assertContains('Treatment', $this->headings($result));
        $this->assertSectionShape($result);
    }

    public function test_english_falls_back_to_the_document_outline_when_the_model_is_down(): void
    {
        $this->fakeModel(null, 500);

        $result = app(RagService::class)->ask('What is dengue?', 'en');

        $this->assertSame(TopicOutline::fromText($this->doc('en', 'dengue.txt'))['sections'], $result['sections']);
        $this->assertSame(['dengue.txt'], $result['sources']);
    }

    public function test_english_old_style_json_without_sections_still_gets_the_whole_topic(): void
    {
        $this->fakeModel(['answer' => 'Dengue is an infection spread by mosquitoes.', 'points' => []]);

        $result = app(RagService::class)->ask('What is dengue?', 'en');

        $this->assertSame('Dengue is an infection spread by mosquitoes.', $result['answer']);
        $this->assertSame(TopicOutline::fromText($this->doc('en', 'dengue.txt'))['sections'], $result['sections']);
    }

    // ------------------------------------------------------------------ Tagalog

    public function test_tagalog_sends_the_full_document_and_falls_back_to_all_its_sections(): void
    {
        $this->fakeModel('{"title": "Tigdas", "answer": "Ang tigdas ay', 200);

        $result = app(RagService::class)->ask('Ano ang tigdas?', 'tl');

        $this->assertSame(['measles.txt'], $result['sources']);
        $headings = $this->headings($result);
        foreach (['Mga Palatandaan at Sintomas', 'Paggamot', 'Pag-iwas'] as $heading) {
            $this->assertContains($heading, $headings);
        }
        $this->assertSectionShape($result);

        Http::assertSent(function (Request $r): bool {
            if (! str_contains($r->url(), '/api/chat')) {
                return false;
            }
            $messages = $r['messages']; $user = end($messages)['content'];

            return str_contains($user, 'Paggamot') && str_contains($user, 'Pag-iwas')
                && $r['options']['num_predict'] === 1500
                && ! str_contains($r['messages'][0]['content'], 'Sagutin lamang ang eksaktong tinatanong');
        });
    }
}
