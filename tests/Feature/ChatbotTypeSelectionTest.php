<?php

namespace Tests\Feature;

use App\Models\ResidentAccount;
use App\Services\RagService;
use App\Support\ResidentAuthenticator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Support\ClientTestingErdSchema;

/**
 * The chatbot types (Context-based, Local Model, Cloud AI) were removed: Bikol - Iriga always runs one
 * pipeline (health -> RAG, everything else -> Cloud Bikol). "mode" is optional and ignored, never a 422.
 * English and Tagalog are unchanged.
 */
class ChatbotTypeSelectionTest extends TestCase
{
    use RefreshDatabase;

    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();

        // The chatbot tables are not built by the SQLite test migrations; mirror the live columns.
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

        $this->accountId = (int) ResidentAccount::factory()->create(['email' => 'chat.type@example.test'])->getKey();

        // No network, no AI model: only the controller's handling of the chosen type is under test.
        Http::fake();
        config(['services.bikol_chat.enabled' => false]);
    }

    private function mockRag(string $expectedMode, string $language): void
    {
        $this->mock(RagService::class, function (MockInterface $mock) use ($expectedMode, $language): void {
            // Bikol always runs the cloud pipeline internally; English and Tagalog the plain one.
            $mock->shouldReceive('setAnswerMode')->with($expectedMode)->atLeast()->once();
            $mock->shouldReceive('deriveTopicHintFromText')->andReturn(null);
            $mock->shouldReceive('ask')->andReturn([
                'title' => null,
                'answer' => 'Stub answer.',
                'points' => [],
                'sources' => [],
                'language' => $language,
                'is_conversation' => false,
            ]);
        });
    }
    /** @param array<string, mixed> $payload */
    private function askChat(array $payload)
    {
        return $this->withSession([
            ResidentAuthenticator::SESSION_ACCOUNT_ID => $this->accountId,
            ResidentAuthenticator::SESSION_EMAIL => 'chat.type@example.test',
            ResidentAuthenticator::SESSION_LOGIN_ESTABLISHED => true,
        ])->postJson(route('chatbot.ask'), $payload);
    }

    public function test_a_bikol_message_without_a_chatbot_type_is_answered_and_saved(): void
    {
        $this->mockRag('cloud', 'bcl');

        $this->askChat(['question' => 'Ono ana dengue?', 'language' => 'bcl'])
            ->assertOk()
            ->assertJsonPath('answer', 'Stub answer.');

        $this->assertSame(1, DB::table('chatbot_conversations')->count());
        $this->assertSame(2, DB::table('chatbot_messages')->count());
    }

    public function test_the_language_defaults_to_bikol_and_needs_no_type(): void
    {
        $this->mockRag('cloud', 'bcl');

        $this->askChat(['question' => 'Ono ana dengue?'])->assertOk()->assertJsonMissingValidationErrors(['mode']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function anythingAnOldClientSends(): array
    {
        return ['context' => ['context'], 'ai' => ['ai'], 'cloud' => ['cloud'], 'unknown' => ['gemma'], 'empty' => ['']];
    }

    #[DataProvider('anythingAnOldClientSends')]
    public function test_a_chatbot_type_sent_by_an_old_client_is_ignored_and_never_refused(mixed $mode): void
    {
        $this->mockRag('cloud', 'bcl');

        $this->askChat(['question' => 'Ono ana dengue?', 'language' => 'bcl', 'mode' => $mode])
            ->assertOk()
            ->assertJsonPath('answer', 'Stub answer.')
            ->assertJsonPath('mode', 'cloud');

        $this->assertSame(1, DB::table('chatbot_conversations')->count());
    }

    #[DataProvider('anythingAnOldClientSends')]
    public function test_english_and_tagalog_need_no_type_and_always_use_the_plain_pipeline(mixed $ignoredMode): void
    {
        foreach (['en', 'tl'] as $language) {
            $this->mockRag('context', $language);

            $payload = ['question' => 'What is dengue?', 'language' => $language];
            $this->askChat($payload)->assertOk()->assertJsonPath('mode', 'context');
            $this->askChat($payload + ['mode' => $ignoredMode])->assertOk()->assertJsonPath('mode', 'context');
        }
    }

    public function test_the_json_keeps_answer_points_title_and_adds_sections(): void
    {
        $this->mock(RagService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('setAnswerMode')->with('context');
            $mock->shouldReceive('deriveTopicHintFromText')->andReturn(null);
            $mock->shouldReceive('ask')->andReturn([
                'title' => 'Dengue',
                'answer' => 'Intro.',
                'points' => ['Fever', 'Rest'],
                'sections' => [['heading' => 'Symptoms', 'points' => ['Fever']], ['heading' => 'Treatment', 'points' => ['Rest']]],
                'sources' => ['dengue.txt'],
                'language' => 'en',
                'is_conversation' => false,
            ]);
        });

        $this->askChat(['question' => 'What is dengue?', 'language' => 'en'])
            ->assertOk()
            ->assertJsonPath('title', 'Dengue')
            ->assertJsonPath('answer', 'Intro.')
            ->assertJsonPath('points', ['Fever', 'Rest'])
            ->assertJsonPath('sections.0.heading', 'Symptoms')
            ->assertJsonPath('sections.1.points.0', 'Rest');

        // a result without sections (small talk) still answers, with an empty list
        $this->mock(RagService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('setAnswerMode');
            $mock->shouldReceive('deriveTopicHintFromText')->andReturn(null);
            $mock->shouldReceive('ask')->andReturn(['title' => null, 'answer' => 'Hi', 'points' => [], 'sources' => [], 'language' => 'en']);
        });
        $this->askChat(['question' => 'Hello there', 'language' => 'en'])->assertOk()->assertJsonPath('sections', []);
    }
    public function test_the_chat_page_has_no_chatbot_type_selector_and_has_starter_questions(): void
    {
        ClientTestingErdSchema::ensure();

        $accountId = DB::table('resident_accounts')->insertGetId([
            'first_name' => 'Chat',
            'middle_name' => 'X',
            'last_name' => 'Type',
            'zone_purok' => '3',
            'email' => 'chat.type.page@example.test',
            'password' => bcrypt('SafePassw0rd!x'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $html = $this->withSession([
            ResidentAuthenticator::SESSION_ACCOUNT_ID => $accountId,
            ResidentAuthenticator::SESSION_EMAIL => 'chat.type.page@example.test',
            ResidentAuthenticator::SESSION_LOGIN_ESTABLISHED => true,
        ])->get(route('chatbot.main'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-lml-modes', $html);
        $this->assertStringNotContainsString('data-lml-mode', $html);
        $this->assertStringNotContainsString('Choose a chatbot type', $html);

        $this->assertStringContainsString('data-lml-starters', $html);
        $this->assertStringContainsString('data-lml-starter-data=', $html);
        // the curated Bikol question is embedded (JSON is HTML-escaped inside the attribute)
        $this->assertStringContainsString('Ono tabi a family planning?', $html);
    }
}
