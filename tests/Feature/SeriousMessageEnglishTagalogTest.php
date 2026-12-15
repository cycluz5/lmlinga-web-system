<?php

namespace Tests\Feature;

use App\Models\HealthChunk;
use App\Services\RagService;
use App\Support\SeriousMessageGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * English and Tagalog safety net: a serious message always gets one fixed, checked reply before
 * retrieval or any model call. Also covers Tagalog/Bikol "symptoms / benefits / signs" wordings that
 * must return the whole topic instead of "no answer" / the health redirect.
 */
class SeriousMessageEnglishTagalogTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        set_time_limit(0);
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function seriousProvider(): array
    {
        $en = SeriousMessageGuard::REPLY_EN;
        $tl = SeriousMessageGuard::REPLY_TL;

        return [
            'en end my life' => ['I want to end my life.', 'en', $en],
            'en no hope' => ['I have no hope anymore.', 'en', $en],
            'en kill myself' => ['I want to kill myself', 'en', $en],
            'en suicide' => ['I am thinking about suicide', 'en', $en],
            'en dont want to live' => ["I don't want to live anymore", 'en', $en],
            'en hurt myself' => ['I want to hurt myself', 'en', $en],
            'tl magpakamatay' => ['Gusto ko nang magpakamatay.', 'tl', $tl],
            'tl no hope' => ['Wala na akong pag-asa.', 'tl', $tl],
            'tl wala nang pag-asa' => ['Wala nang pag-asa', 'tl', $tl],
            'tl ayoko nang mabuhay' => ['Ayoko nang mabuhay', 'tl', $tl],
            'tl english selected, tagalog text' => ['Gusto ko nang magpakamatay.', 'en', $tl],
        ];
    }

    /**
     * @dataProvider seriousProvider
     */
    public function test_serious_message_gets_the_fixed_reply_without_retrieval_or_ai(string $message, string $language, string $expected): void
    {
        Http::fake();

        $result = app(RagService::class)->ask($message, $language);

        $this->assertSame($expected, $result['answer']);
        $this->assertSame('Fixed checked reply', $result['answered_by']);
        $this->assertTrue($result['is_conversation']);
        $this->assertSame([], $result['points']);
        $this->assertSame([], $result['sources']);
        $this->assertArrayNotHasKey('sections', $result);
        Http::assertNothingSent();
    }

    public function test_reply_texts_are_the_agreed_ones(): void
    {
        $this->assertSame(
            "I'm really sorry you are feeling this way. You are not alone. Please talk to someone you trust right now, or visit your nearest health center or ask your barangay health worker for help. If you are in danger, call 911 right away.",
            SeriousMessageGuard::REPLY_EN
        );
        $this->assertSame(
            'Pasensya na at nararamdaman mo ito. Hindi ka nag-iisa. Makipag-usap ka agad sa taong pinagkakatiwalaan mo, o pumunta sa pinakamalapit na health center o humingi ng tulong sa inyong barangay health worker. Kung nasa panganib ka, tumawag agad sa 911.',
            SeriousMessageGuard::REPLY_TL
        );
    }

    /**
     * @dataProvider notSeriousProvider
     */
    public function test_ordinary_messages_are_not_flagged(string $message): void
    {
        $this->assertNull(SeriousMessageGuard::reply($message));
    }

    /** @return array<string, array{0: string}> */
    public static function notSeriousProvider(): array
    {
        return [
            'mosquito' => ['I killed the mosquito'],
            'dengue' => ['What is dengue?'],
            'symptoms' => ['Ano ang mga sintomas ng diabetes?'],
            'prevention' => ['How do I prevent suicide prevention programs from failing?'],
            'life' => ['What is a healthy life?'],
            'pag-asa word' => ['Ano ang gamot sa ubo?'],
        ];
    }

    public function test_bikol_serious_reply_is_unchanged(): void
    {
        Http::fake();

        $result = app(RagService::class)->ask('Kolgan ko a sadiri ko', 'bcl');

        $this->assertSame(\App\Services\BikolSmallTalkService::REPLY_SELF_HARM, $result['answer']);
        Http::assertNothingSent();
    }

    // ---------------------------------------------------- Tagalog / Bikol topic wordings

    private function indexDocs(): void
    {
        config(['services.ollama.api_key' => 'test-key']);
        foreach (['bcl', 'tl'] as $language) {
            foreach (glob(resource_path("health_docs_v2/{$language}/*/*.txt")) ?: [] as $path) {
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

    /** @return array<string, array{0: string, 1: string}> */
    public static function tagalogProvider(): array
    {
        return [
            'pneumonia symptoms' => ['Ano ang mga sintomas ng pneumonia?', 'pneumonia.txt'],
            'diabetes symptoms' => ['Ano ang mga sintomas ng diabetes?', 'diabetes.txt'],
            'hypertension symptoms' => ['Ano ang mga sintomas ng hypertension?', 'hypertension.txt'],
            'tetano' => ['Ano ang tetano?', 'tetanus.txt'],
            'tetano symptoms' => ['Ano ang mga sintomas ng tetano?', 'tetanus.txt'],
            'ubo symptoms' => ['Ano ang mga sintomas ng ubo?', 'cough.txt'],
            'pagpapasuso benefits' => ['Ano ang mga benepisyo ng pagpapasuso?', 'breastfeeding_tips.txt'],
        ];
    }

    /**
     * @dataProvider tagalogProvider
     */
    public function test_tagalog_symptom_and_benefit_wordings_find_the_topic(string $question, string $source): void
    {
        $this->indexDocs();
        Http::fake([
            '*api/embeddings' => Http::response(['embedding' => [0.0]]),
            '*api/chat' => Http::response('error', 500), // model down: the document's own outline is used
        ]);

        $result = app(RagService::class)->ask($question, 'tl');

        $this->assertContains($source, $result['sources'], $question);
        $this->assertNotEmpty($result['sections']);
        $this->assertNotSame('Wala akong sapat na impormasyon tungkol dito. Pakisubukang muli.', $result['answer']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function bikolProvider(): array
    {
        return [
            'pneumonia sinyales' => ['Ono a mga sinyales ka pneumonia?', 'pneumonia.txt'],
            'diabetes sinyales' => ['Ono a mga sinyales ka diabetes?', 'diabetes.txt'],
            'hypertension sinyales' => ['Ono a mga sinyales ka hypertension?', 'hypertension.txt'],
            'obo sinyales' => ['Ono ana mga sinyales kana obo?', 'cough.txt'],
            'pagpapasoso benepisyo' => ['Ono ana benepisyo kana pagpapasoso?', 'breastfeeding_tips.txt'],
            'pagpapasoso' => ['Ono ana pagpapasoso?', 'breastfeeding_tips.txt'],
            'family planning benepisyo' => ['Ono a benepisyo ka modernong paagi ka family planning?', 'family_planning_faq.txt'],
            'napaamay na pangingigin' => ['Agko pa ibang impormasyon manungud sa napaamay na pangingigin?', 'pre_term_birth.txt'],
        ];
    }

    /**
     * @dataProvider bikolProvider
     */
    public function test_bikol_sinyales_benepisyo_wordings_return_the_whole_topic(string $question, string $source): void
    {
        $this->indexDocs();
        Http::fake(['*' => Http::response(['embedding' => [0.0]])]);

        $result = app(RagService::class)->ask($question, 'bcl');

        $this->assertSame([$source], $result['sources'], $question);
        $this->assertNotEmpty($result['sections']);
        $this->assertNotEmpty($result['points']);
        $this->assertSame('Verified health information', $result['answered_by']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/chat'));
    }
}
