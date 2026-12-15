<?php

namespace Tests\Feature;

use App\Models\HealthChunk;
use App\Models\ResidentAccount;
use App\Services\BikolCloudChatService;
use App\Services\BikolIrigaTerms;
use App\Services\BikolSmallTalkService;
use App\Support\ResidentAuthenticator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Question and answer tests for the single Bikol - Iriga chat pipeline, through the real chat endpoint
 * (controller, RAG retrieval over the real verified documents, small-talk routing). Only the AI models
 * are faked (no network). The old chatbot types (context / local model / cloud) are gone: a "mode" sent by an
 * old client is ignored.
 *
 *   Health question   answered with the FULL verified document of the topic (title, intro, sections),
 *                     word for word; no AI model is called.
 *   Everything else   (greeting, small talk, time/date, unrelated, no document) is answered by Cloud Bikol (Gemma);
 *                     when the cloud cannot be reached the canned Bikol reply is returned.
 *   Serious message   always the team's fixed, checked reply, no model is called.
 */
class ChatbotThreeTypesQuestionAnswerTest extends TestCase
{
    use RefreshDatabase;

    private const LOCAL_REPLY = 'Maray man ako, salamat!';
    private const CLOUD_REPLY = 'Maray man ako, ika man?';

    private int $accountId;

    /** Http::fake() cannot be overridden once set (the first stub wins), so a test fakes the models exactly once. */
    private bool $modelsFaked = false;

    protected function setUp(): void
    {
        parent::setUp();
        set_time_limit(0);

        if (! Schema::hasTable('chatbot_conversations')) {
            Schema::create('chatbot_conversations', function (Blueprint $table): void {
                $table->id('conversation_id');
                $table->unsignedBigInteger('account_id');
                $table->string('title', 150)->nullable();
                $table->boolean('is_pinned')->default(false);
                $table->timestamp('last_message_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('chatbot_messages')) {
            Schema::create('chatbot_messages', function (Blueprint $table): void {
                $table->id('message_id');
                $table->unsignedBigInteger('conversation_id');
                $table->string('sender', 20);
                $table->text('message_text');
                $table->string('language', 10)->nullable();
                $table->string('category', 50)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        // The real Bikol - Iriga verified documents are what the chatbot retrieves from.
        foreach (glob(resource_path('health_docs_v2/bcl/*/*.txt')) ?: [] as $path) {
            HealthChunk::create([
                'language' => 'bcl',
                'category' => basename(dirname($path)),
                'source_file' => basename($path),
                'chunk_index' => 0,
                'content' => (string) file_get_contents($path),
                'embedding' => [0.0],
            ]);
        }

        $this->accountId = (int) ResidentAccount::factory()->create(['email' => 'chat.qa@example.test'])->getKey();

        config([
            'services.ollama.api_key' => 'test-key',
            'services.bikol_chat.enabled' => true,
            'services.bikol_chat.gate_enabled' => true,
            'services.bikol_chat.gate_min_confidence' => 0.75,
            'services.bikol_chat.send_context' => false,
            'services.bikol_chat.reviewed_enabled' => false,   // the reviewed-replies layer has its own tests
        ]);
    }

    protected function tearDown(): void
    {
        BikolSmallTalkService::useMode('ai');
        BikolSmallTalkService::useHistory([]);
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    /** @param list<string> $cloudReplies answers of the cloud model, in order (the last one repeats) */
    private function fakeModels(array $cloudReplies = [self::CLOUD_REPLY], string $localReply = self::LOCAL_REPLY): void
    {
        $this->modelsFaked = true;
        $cloud = Http::sequence();
        foreach ($cloudReplies as $text) {
            $cloud->push(['message' => ['content' => $text]]);
        }
        $cloud->whenEmpty(Http::response(['message' => ['content' => end($cloudReplies)]]));

        Http::fake([
            '*api/embeddings' => Http::response(['embedding' => [0.0]]),
            'ollama.com/*' => $cloud,                                                    // Cloud AI (Gemma)
            '*/api/chat' => Http::response(['message' => ['content' => $localReply]]),   // local trained model
        ]);
    }

    /** @return array<string, mixed> */
    private function askChat(string $question, ?string $oldClientMode = null): array
    {
        if (! $this->modelsFaked) {
            $this->fakeModels();
        }

        $payload = ['question' => $question, 'language' => 'bcl'];
        if ($oldClientMode !== null) {
            $payload['mode'] = $oldClientMode;
        }

        $response = $this->withSession([
            ResidentAuthenticator::SESSION_ACCOUNT_ID => $this->accountId,
            ResidentAuthenticator::SESSION_EMAIL => 'chat.qa@example.test',
            ResidentAuthenticator::SESSION_LOGIN_ESTABLISHED => true,
        ])->postJson(route('chatbot.ask'), $payload);

        $response->assertOk();

        return $response->json();
    }
    private static function isCloudCall(Request $request): bool
    {
        return str_contains($request->url(), 'ollama.com/api/chat');
    }

    private static function isLocalModelCall(Request $request): bool
    {
        return str_contains($request->url(), '/api/chat') && ! self::isCloudCall($request);
    }

    private function assertNoModelWasCalled(): void
    {
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/api/chat'));
    }

    private function documentText(string $file): string
    {
        $paths = glob(resource_path('health_docs_v2/bcl/*/' . $file)) ?: [];
        $this->assertNotEmpty($paths, "document {$file} exists");

        return $this->normalize((string) file_get_contents($paths[0]));
    }

    private function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = str_replace(['’', '‘', '“', '”', '–', '—'], ["'", "'", '"', '"', '-', '-'], $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Every line the chatbot returned must be text of the document: nothing is made up. */
    private function assertEveryLineIsFromTheDocument(array $reply, string $file): void
    {
        $document = $this->documentText($file);
        $checked = 0;
        foreach (array_merge([(string) $reply['answer']], array_map('strval', $reply['points'])) as $part) {
            foreach (preg_split('/\R+/u', $part) ?: [] as $line) {
                $line = $this->normalize(ltrim(trim($line), "-•* \t"));
                if (mb_strlen($line) < 12) {
                    continue;
                }
                $this->assertStringContainsString($line, $document, "a returned line is not in {$file}");
                $checked++;
            }
        }
        $this->assertGreaterThan(0, $checked, 'the reply has text');
    }

    private function allText(array $reply): string
    {
        return trim((string) $reply['answer'] . "\n" . implode("\n", array_map('strval', $reply['points'])));
    }

    /** Every non-empty line of the verified document must be in the reply (intro, a heading or a point). */
    private function assertWholeDocumentIsReturned(array $reply, string $file): void
    {
        $replyText = $this->normalize(
            (string) $reply['title'] . "\n" . $reply['answer'] . "\n" . $this->sectionsText($reply)
        );
        $path = (glob(resource_path('health_docs_v2/bcl/*/' . $file)) ?: [])[0];
        $checked = 0;
        foreach (preg_split('/\R+/u', (string) file_get_contents($path)) ?: [] as $line) {
            $line = $this->normalize(rtrim(ltrim(trim($line), "-•* \t"), ': '));
            if (mb_strlen($line) < 4) {
                continue;
            }
            $this->assertStringContainsString($line, $replyText, "a line of {$file} is missing from the reply");
            $checked++;
        }
        $this->assertGreaterThan(5, $checked);
    }

    private function sectionsText(array $reply): string
    {
        $parts = [];
        foreach ($reply['sections'] as $section) {
            $parts[] = $section['heading'];
            foreach ($section['points'] as $point) {
                $parts[] = $point;
            }
        }

        return implode("\n", $parts);
    }

    // ------------------------------------------------------------------ 1. health questions: the whole topic document

    /** @return array<string, array{0: string, 1: string, 2: string, 3: ?string}> */
    public static function healthQuestions(): array
    {
        $questions = [
            ['Ono ana hika?', 'asthma.txt', 'osad na pang maubanang kondisyon'],
            ['Ono ana diyagnosis kana hika?', 'asthma.txt', 'Diri madaling maisihan ana hika'],
            ['Ono ana atake sa poso?', 'heart_attack.txt', 'nagbabarahan ana mga ugat kana poso'],
            ['Paono binubulong ana Leptospirosis?', 'leptospirosis.txt', 'Penicillin'],
            ['Ono ana alangkaw na presyon kana rogo?', 'high_blood_pressure.txt', 'puwersang nalilikha kapag ibinubusol kana rogo'],
        ];
        $cases = [];
        // null = a new client (no type at all); the others are old clients that still send a type.
        foreach ([null, 'context', 'ai'] as $oldMode) {
            foreach ($questions as [$question, $file, $phrase]) {
                $cases[($oldMode ?? 'no mode') . ": {$question}"] = [$oldMode, $question, $file, $phrase];
            }
        }

        return $cases;
    }

    #[DataProvider('healthQuestions')]
    public function test_a_health_question_is_answered_with_the_whole_verified_document_and_no_ai_model(
        ?string $oldMode,
        string $question,
        string $file,
        string $phrase
    ): void {
        $this->assertStringContainsString($this->normalize($phrase), $this->documentText($file));

        $reply = $this->askChat($question, $oldMode);

        $this->assertSame([$file], $reply['sources']);
        $this->assertStringContainsString($this->normalize($phrase), $this->normalize($this->allText($reply) . $this->sectionsText($reply)));
        $this->assertEveryLineIsFromTheDocument($reply, $file);
        $this->assertWholeDocumentIsReturned($reply, $file);
        $this->assertSame('Verified health information', $reply['answered_by']);
        $this->assertNotEmpty($reply['sections'], 'the topic comes organised in sections');
        $this->assertNoModelWasCalled();
    }

    public function test_the_sections_have_the_heading_and_points_shape_and_match_the_flat_points(): void
    {
        $reply = $this->askChat('Ono ana hika?');

        $this->assertIsArray($reply['sections']);
        $flat = [];
        foreach ($reply['sections'] as $section) {
            $this->assertSame(['heading', 'points'], array_keys($section));
            $this->assertIsString($section['heading']);
            $this->assertIsArray($section['points']);
            $this->assertNotEmpty($section['points']);
            foreach ($section['points'] as $point) {
                $this->assertIsString($point);
                $flat[] = $point;
            }
        }
        $this->assertSame($flat, $reply['points'], 'points stays the flat list of every section point');
        $this->assertNotNull($reply['title']);
    }

    public function test_a_chat_message_is_saved_in_the_history_with_its_headings(): void
    {
        $reply = $this->askChat('Ono ana hika?');

        $saved = \Illuminate\Support\Facades\DB::table('chatbot_messages')->where('sender', 'Chatbot')->value('message_text');
        $this->assertStringContainsString($reply['sections'][0]['heading'], (string) $saved);
        $this->assertStringContainsString('• ' . $reply['sections'][0]['points'][0], (string) $saved);
    }

    // ------------------------------------------------------------------ 2. everything else: Cloud Bikol, canned reply when offline

    public function test_every_other_message_is_answered_by_cloud_bikol_whatever_old_type_is_sent(): void
    {
        foreach ([null, 'context', 'ai', 'cloud'] as $oldMode) {
            $this->modelsFaked = false;
            $reply = $this->askChat('Kumusta ka?', $oldMode);

            $this->assertSame(self::CLOUD_REPLY, $reply['answer'], (string) $oldMode);
            $this->assertSame(BikolCloudChatService::ANSWERED_BY, $reply['answered_by']);
            $this->assertSame([], $reply['sources']);
            $this->assertSame([], $reply['sections']);
        }
        Http::assertNotSent(fn (Request $r) => self::isLocalModelCall($r));
    }

    public function test_the_cloud_gets_the_key_and_the_gemma_model(): void
    {
        $this->askChat('Kumusta ka?');

        Http::assertSent(fn (Request $r) => self::isCloudCall($r)
            && $r->hasHeader('Authorization', 'Bearer test-key')
            && $r['model'] === 'gemma4:31b-cloud');
    }

    public function test_an_unrelated_message_goes_to_cloud_bikol_and_not_to_a_health_document(): void
    {
        $reply = $this->askChat('Ono tabi ana presyo kana bigas?');

        $this->assertSame([], $reply['sources']);
        $this->assertSame(self::CLOUD_REPLY, $reply['answer']);
    }

    public function test_cloud_bikol_gives_the_teams_fixed_reply_when_gemma_says_it_is_a_health_question(): void
    {
        $this->fakeModels([BikolCloudChatService::HEALTH_NO_INFO]);

        $reply = $this->askChat('Ono a paborito mong pagkaon?');

        $this->assertSame('Fixed checked reply', $reply['answered_by']);
        $this->assertStringNotContainsString(BikolCloudChatService::HEALTH_NO_INFO, $reply['answer']);
        $this->assertNotSame('', trim($reply['answer']));
        $this->assertSame(app(BikolIrigaTerms::class)->healthRedirect() ?: $reply['answer'], $reply['answer']);
    }

    private function fakeCloudDown(): void
    {
        $this->modelsFaked = true;
        Http::fake([
            '*api/embeddings' => Http::response(['embedding' => [0.0]]),
            'ollama.com/*' => Http::response('error', 500),
        ]);
    }

    public function test_when_the_cloud_is_down_a_greeting_gets_the_canned_bikol_reply(): void
    {
        $this->fakeCloudDown();

        $reply = $this->askChat('Maray na aga');

        $this->assertNotSame(BikolCloudChatService::OFFLINE_MESSAGE, $reply['answer']);
        $this->assertNotSame('', trim($reply['answer']));
        $this->assertSame('Canned reply (cloud offline)', $reply['answered_by']);
        $this->assertSame([], $reply['sources']);
        Http::assertNotSent(fn (Request $r) => self::isLocalModelCall($r));
    }

    public function test_when_the_cloud_is_down_other_messages_get_the_canned_health_redirect(): void
    {
        $this->fakeCloudDown();

        $reply = $this->askChat('Ono a paborito mong pagkaon?');

        $this->assertSame(app(BikolIrigaTerms::class)->healthRedirect(), $reply['answer']);
        $this->assertNotSame(BikolCloudChatService::OFFLINE_MESSAGE, $reply['answer']);
        $this->assertSame('Canned reply (cloud offline)', $reply['answered_by']);
    }

    public function test_when_the_cloud_is_down_a_time_question_gets_the_real_clock(): void
    {
        $this->fakeCloudDown();

        $reply = $this->askChat('Ono nang oras ngonyan?');

        $this->assertStringStartsWith('Ngowan,', $reply['answer']);
        $this->assertSame('Canned reply (cloud offline)', $reply['answered_by']);
    }

    public function test_when_the_cloud_is_down_a_health_question_is_still_answered_from_the_documents(): void
    {
        $this->fakeCloudDown();

        $reply = $this->askChat('Ono ana hika?');

        $this->assertSame(['asthma.txt'], $reply['sources']);
        $this->assertWholeDocumentIsReturned($reply, 'asthma.txt');
        Http::assertNotSent(fn (Request $r) => self::isCloudCall($r));
    }
    // ------------------------------------------------------------------ polite filler words
    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function questionsWithFillerWords(): array
    {
        // [question with tabi / raw / man, the same question without it, phrase that must come from the document]
        return [
            'tabi + a hika' => ['Ono tabi a hika?', 'Ono a hika?', 'osad na pang maubanang kondisyon'],
            'tabi + ana hika' => ['Ono tabi ana hika?', 'Ono ana hika?', 'osad na pang maubanang kondisyon'],
            'raw + hika' => ['Ono raw a hika?', 'Ono a hika?', 'osad na pang maubanang kondisyon'],
            'man + hika' => ['Ono man ana hika?', 'Ono ana hika?', 'osad na pang maubanang kondisyon'],
            'tabi + dengue' => ['Ono tabi a dengue?', 'Ono a dengue?', 'mga impeksyon na pwedeng magka'],
            'tabi + autism' => ['Ono tabi ana autism?', 'Ono ana autism?', 'autism'],
        ];
    }

    #[DataProvider('questionsWithFillerWords')]
    public function test_polite_filler_words_do_not_change_which_document_answers(string $withFiller, string $plain, string $phrase): void
    {
        $this->fakeModels();
        $expected = $this->askChat($plain);
        $this->assertNotEmpty($expected['sources'], "precondition: '{$plain}' is answered from a document");

        $reply = $this->askChat($withFiller);

        $this->assertSame($expected['sources'], $reply['sources'], "'{$withFiller}' must use the same document as '{$plain}'");
        $this->assertStringContainsStringIgnoringCase($phrase, $this->allText($reply) . "\n" . $this->sectionsText($reply));
    }

    public function test_a_filler_word_alone_does_not_make_an_unrelated_question_match_a_document(): void
    {
        $this->fakeModels();

        $reply = $this->askChat('Ono tabi ana presyo kana bigas?');

        $this->assertSame([], $reply['sources'], 'an everyday question with tabi must still not be answered from a health document');
    }

    // ------------------------------------------------------------------ topic names that used to reach the wrong document
    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function topicNamesThatMissedTheirDocument(): array
    {
        // [question, documents that may answer it]
        return [
            "sip'on with an apostrophe" => ["Ono ana paglikay sa sip'on?", ['common_cold.txt', 'runny_nose.txt']],
            'pag udo-udo (diarrhea)' => ['Ono a paglikay sa pag udo-udo?', ['diarrhea.txt', 'diarrhea_2.txt']],
            'kapansanan sa pag-iisip ka igin' => ['Ono a kwasa ka kapansanan sa pag-iisip ka igin?', ['save_your_baby_mental_retardation.txt']],
        ];
    }

    #[DataProvider('topicNamesThatMissedTheirDocument')]
    public function test_the_names_residents_use_reach_their_own_document(string $question, array $documents): void
    {
        $this->fakeModels();

        $reply = $this->askChat($question);

        $this->assertNotEmpty($reply['sources'], "'{$question}' must be answered from a document");
        foreach ($reply['sources'] as $source) {
            $this->assertContains($source, $documents, "'{$question}' was answered from {$source}");
        }
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function topicsWhoseDocumentHasNoDefinition(): array
    {
        return [
            'pag-aataman ka igin' => ['Ono ana pag-aataman ka igin?', ['baby_is_a_champion.txt']],
            'kakulangan sa micronutrient' => ['Ono ana kakulangan sa micronutrient?', ['micronutrient_deficiency.txt']],
        ];
    }

    /**
     * These two documents have no definition section, so "no information" is the right reply. What must never happen is an
     * answer from another document (before the names were added, "pag-aataman ka igin" returned autism.txt).
     */
    #[DataProvider('topicsWhoseDocumentHasNoDefinition')]
    public function test_a_topic_name_never_gets_an_answer_from_another_document(string $question, array $ownDocument): void
    {
        $this->fakeModels();

        $reply = $this->askChat($question);

        foreach ($reply['sources'] as $source) {
            $this->assertContains($source, $ownDocument, "'{$question}' was answered from {$source}");
        }
    }

    public function test_who_are_you_is_not_answered_with_a_health_document(): void
    {
        $this->fakeModels();

        $reply = $this->askChat('Siisay ika?');

        $this->assertSame([], $reply['sources'], '"Siisay ika?" must not select a health document');
    }

    // ------------------------------------------------------------------ 3. serious message

    /** @return array<string, array{0: ?string}> */
    public static function oldClientTypes(): array
    {
        return ['no type' => [null], 'context' => ['context'], 'ai' => ['ai'], 'cloud' => ['cloud']];
    }

    #[DataProvider('oldClientTypes')]
    public function test_a_serious_message_always_gets_the_fixed_checked_reply_and_no_model_is_called(?string $oldMode): void
    {
        $reply = $this->askChat('Uda na akong pag-asa', $oldMode);

        $this->assertSame(BikolSmallTalkService::REPLY_NO_HOPE, $reply['answer']);
        $this->assertSame([], $reply['sources']);
        $this->assertNoModelWasCalled();
    }
}
