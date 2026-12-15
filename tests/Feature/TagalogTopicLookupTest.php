<?php

namespace Tests\Feature;

use App\Models\HealthChunk;
use App\Services\RagService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tagalog lookup: natural Tagalog spellings find the right document, similar topics are told apart,
 * and an apologetic model intro never contradicts the full-topic sections.
 */
class TagalogTopicLookupTest extends TestCase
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

    private function fakeModel(string|array|null $content): void
    {
        Http::fake([
            '*api/embeddings' => Http::response(['embedding' => [0.0]]),
            '*api/chat' => Http::response(
                $content === null ? 'error' : ['message' => ['content' => is_array($content) ? json_encode($content) : $content]],
                $content === null ? 500 : 200
            ),
        ]);
    }

    private function aliased(string $question): string
    {
        $rag = app(RagService::class);
        $method = new \ReflectionMethod($rag, 'appendTagalogTopicAliases');
        $method->setAccessible(true);

        return $method->invoke($rag, $question);
    }

    public function test_kidney_cancer_alias_does_not_pull_in_other_cancers(): void
    {
        $out = $this->aliased('Ano ang kanser sa bato?');

        $this->assertStringContainsString('kidney cancer', $out);
        $this->assertStringNotContainsString('breast', $out);
        $this->assertStringNotContainsString('liver', $out);
        $this->assertStringStartsWith('Ano ang kanser sa bato?', $out);
    }

    public function test_breast_and_liver_cancer_aliases_are_distinct(): void
    {
        $this->assertStringContainsString('breast cancer', $this->aliased('Ano ang kanser sa suso?'));
        $this->assertStringNotContainsString('kidney', $this->aliased('Ano ang kanser sa suso?'));
        $this->assertStringContainsString('liver cancer', $this->aliased('Ano ang kanser sa atay?'));
        $this->assertStringNotContainsString('kidney', $this->aliased('Ano ang kanser sa atay?'));
    }

    public function test_alias_matching_is_case_insensitive_and_ignores_partial_words(): void
    {
        $this->assertStringContainsString('kidney cancer', $this->aliased('KANSER SA BATO po'));
        $this->assertSame('Ano ang bato?', $this->aliased('Ano ang bato?'));
    }

    public function test_high_and_low_blood_pressure_resolve_to_different_documents(): void
    {
        $this->fakeModel(null);
        $rag = app(RagService::class);

        $high = $rag->ask('Ano ang mataas na presyon ng dugo?', 'tl');
        $low = $rag->ask('Ano ang mababang presyon ng dugo?', 'tl');

        $this->assertSame('low_blood_pressure.txt', $low['sources'][0] ?? null);
        $this->assertNotSame('low_blood_pressure.txt', $high['sources'][0] ?? null);
        $this->assertNotEmpty($high['sources']);
    }

    /** @dataProvider slugProvider */
    public function test_every_topic_resolves_from_a_natural_tagalog_phrase(string $slug, string $question): void
    {
        $this->fakeModel(null); // model down: the answer is the document outline, so only retrieval is tested

        $result = app(RagService::class)->ask($question, 'tl');

        $this->assertNotEmpty($result['sources'], "No document for: {$question}");
        $siblings = [
            'diarrhea' => ['diarrhea.txt', 'diarrhea_2.txt'],
            'diarrhea_2' => ['diarrhea.txt', 'diarrhea_2.txt'],
            'hypertension' => ['hypertension.txt', 'high_blood_pressure.txt'],
            'high_blood_pressure' => ['hypertension.txt', 'high_blood_pressure.txt'],
            'first_1000_days_nutrition' => ['first_1000_days_nutrition.txt', 'first_1000_days_nutrition_2.txt'],
            'first_1000_days_nutrition_2' => ['first_1000_days_nutrition.txt', 'first_1000_days_nutrition_2.txt'],
            'family_planning_faq' => ['family_planning_facts.txt', 'family_planning_faq.txt'],
            'family_planning_facts' => ['family_planning_facts.txt', 'family_planning_faq.txt'],
            'influenza' => ['influenza.txt', 'influenza_rainy_season.txt'],
            'influenza_rainy_season' => ['influenza.txt', 'influenza_rainy_season.txt'],
        ];
        $accepted = $siblings[$slug] ?? [$slug . '.txt'];
        $this->assertContains($result['sources'][0], $accepted, "{$question} -> " . implode(',', $result['sources']));
    }

    public static function slugProvider(): array
    {
        return [
            'autism' => ['autism', 'Ano ang autism?'],
            'baby_is_a_champion' => ['baby_is_a_champion', 'Ano ang Baby is a Champion?'],
            'breastfeeding_tips' => ['breastfeeding_tips', 'Ano ang pagpapasuso?'],
            'chickenpox' => ['chickenpox', 'Ano ang bulutong-tubig?'],
            'deworming' => ['deworming', 'Ano ang pagpupurga?'],
            'first_1000_days_nutrition' => ['first_1000_days_nutrition', 'Ano ang nutrisyon sa unang 1000 araw?'],
            'first_1000_days_nutrition_2' => ['first_1000_days_nutrition_2', 'Ano ang pagpapakain sa sanggol?'],
            'malnutrition' => ['malnutrition', 'Ano ang malnutrisyon?'],
            'measles' => ['measles', 'Ano ang tigdas?'],
            'micronutrient_deficiency' => ['micronutrient_deficiency', 'Ano ang kakulangan sa micronutrients?'],
            'newborn_hearing_screening' => ['newborn_hearing_screening', 'Ano ang newborn hearing screening?'],
            'pneumonia' => ['pneumonia', 'Ano ang pneumonia?'],
            'puberty_teen_boy' => ['puberty_teen_boy', 'Ano ang pagbibinata?'],
            'save_your_baby_mental_retardation' => ['save_your_baby_mental_retardation', 'Ano ang mental retardation sa sanggol?'],
            'family_planning_facts' => ['family_planning_facts', 'Ano ang family planning?'],
            'family_planning_faq' => ['family_planning_faq', 'Ano ang makabagong paraan ng family planning?'],
            'one_child_is_enough' => ['one_child_is_enough', 'Ano ang pagkakaroon ng isang anak?'],
            'menopause' => ['menopause', 'Ano ang menopause?'],
            'pre_term_birth' => ['pre_term_birth', 'Ano ang preterm na panganganak?'],
            'tetanus' => ['tetanus', 'Ano ang tetanus?'],
            'allergic_rhinitis' => ['allergic_rhinitis', 'Ano ang allergic rhinitis?'],
            'asthma' => ['asthma', 'Ano ang asthma?'],
            'blood_donation' => ['blood_donation', 'Ano ang pagbibigay ng dugo?'],
            'breast_cancer' => ['breast_cancer', 'Ano ang kanser sa suso?'],
            'cholera' => ['cholera', 'Ano ang kolera?'],
            'chronic_kidney_disease' => ['chronic_kidney_disease', 'Ano ang chronic kidney disease?'],
            'common_cold' => ['common_cold', 'Ano ang sipon at karaniwang sipon?'],
            'constipation' => ['constipation', 'Ano ang pagtitibi?'],
            'cough' => ['cough', 'Ano ang ubo?'],
            'deafness' => ['deafness', 'Ano ang pagkabingi?'],
            'dementia' => ['dementia', 'Ano ang dementia?'],
            'dengue' => ['dengue', 'Ano ang dengue?'],
            'diabetes' => ['diabetes', 'Ano ang diabetes?'],
            'diarrhea' => ['diarrhea', 'Ano ang pagtatae?'],
            'diarrhea_2' => ['diarrhea_2', 'Ano ang pagtatae?'],
            'epilepsy' => ['epilepsy', 'Ano ang epilepsy?'],
            'fever' => ['fever', 'Ano ang lagnat?'],
            'foodborne_illness' => ['foodborne_illness', 'Ano ang sakit mula sa kontaminadong pagkain?'],
            'gender_identity' => ['gender_identity', 'Ano ang gender identity?'],
            'gout' => ['gout', 'Ano ang gout?'],
            'handwashing' => ['handwashing', 'Ano ang paghuhugas ng kamay?'],
            'headache' => ['headache', 'Ano ang sakit ng ulo?'],
            'healthy_teeth' => ['healthy_teeth', 'Ano ang malusog na ngipin?'],
            'heart_attack' => ['heart_attack', 'Ano ang atake sa puso?'],
            'hepatitis' => ['hepatitis', 'Ano ang hepatitis?'],
            'high_blood_pressure' => ['high_blood_pressure', 'Ano ang mataas na presyon ng dugo?'],
            'hiv_and_aids' => ['hiv_and_aids', 'Ano ang HIV at AIDS?'],
            'hypertension' => ['hypertension', 'Ano ang hypertension?'],
            'influenza' => ['influenza', 'Ano ang trangkaso?'],
            'influenza_rainy_season' => ['influenza_rainy_season', 'Ano ang trangkaso tuwing tag-ulan?'],
            'kidney_cancer' => ['kidney_cancer', 'Ano ang kanser sa bato?'],
            'leptospirosis' => ['leptospirosis', 'Ano ang leptospirosis?'],
            'liver_cancer' => ['liver_cancer', 'Ano ang kanser sa atay?'],
            'low_back_pain' => ['low_back_pain', 'Ano ang pananakit ng likod?'],
            'low_blood_pressure' => ['low_blood_pressure', 'Ano ang mababang presyon ng dugo?'],
            'lung_cancer' => ['lung_cancer', 'Ano ang kanser sa baga?'],
            'malaria' => ['malaria', 'Ano ang malaria?'],
            'nausea_vomiting' => ['nausea_vomiting', 'Ano ang pagduduwal at pagsusuka?'],
            'obesity' => ['obesity', 'Ano ang obesity?'],
            'ovarian_cancer' => ['ovarian_cancer', 'Ano ang kanser sa obaryo?'],
            'pinggang_pinoy' => ['pinggang_pinoy', 'Ano ang Pinggang Pinoy?'],
            'rabies' => ['rabies', 'Ano ang rabies?'],
            'rashes' => ['rashes', 'Ano ang pantal sa balat?'],
            'runny_nose' => ['runny_nose', 'Ano ang tumutulong sipon?'],
            'seven_healthy_habits' => ['seven_healthy_habits', 'Ano ang pitong malusog na gawi?'],
            'smoking' => ['smoking', 'Ano ang paninigarilyo?'],
            'sore_throat' => ['sore_throat', 'Ano ang masakit na lalamunan?'],
            'stress' => ['stress', 'Ano ang stress?'],
            'stroke' => ['stroke', 'Ano ang stroke?'],
            'ten_kumainments' => ['ten_kumainments', 'Ano ang sampung kumainments?'],
            'toothache' => ['toothache', 'Ano ang sakit ng ngipin?'],
            'tuberculosis_proper_coughing' => ['tuberculosis_proper_coughing', 'Ano ang tuberkulosis?'],
            'uti_urinary_tract_infection' => ['uti_urinary_tract_infection', 'Ano ang impeksyon sa daanan ng ihi?'],
        ];
    }

    public function test_apologetic_model_intro_is_replaced_by_the_document_intro_when_sections_exist(): void
    {
        $this->fakeModel([
            'title' => 'Tigdas',
            'answer' => 'Pasensya na po, wala pong nabanggit sa dokumento tungkol dito.',
            'sections' => [['heading' => 'Paggamot', 'points' => ['Magpahinga at uminom ng maraming tubig.']]],
        ]);

        $result = app(RagService::class)->ask('Ano ang tigdas?', 'tl');

        $this->assertNotEmpty($result['sections']);
        $this->assertDoesNotMatchRegularExpression('/pasensya|wala pong/iu', $result['answer']);
    }

    public function test_apologetic_english_intro_is_replaced_when_sections_exist(): void
    {
        $this->fakeModel([
            'title' => 'Measles',
            'answer' => 'Sorry, the document does not mention this.',
            'sections' => [['heading' => 'Treatment', 'points' => ['Rest and drink plenty of fluids.']]],
        ]);

        $result = app(RagService::class)->ask('What is measles?', 'en');

        $this->assertNotEmpty($result['sections']);
        $this->assertDoesNotMatchRegularExpression('/sorry|does not mention/iu', $result['answer']);
    }

    public function test_a_normal_intro_is_kept(): void
    {
        $this->fakeModel([
            'title' => 'Tigdas',
            'answer' => 'Ang tigdas ay isang nakahahawang sakit.',
            'sections' => [['heading' => 'Paggamot', 'points' => ['Magpahinga.']]],
        ]);

        $result = app(RagService::class)->ask('Ano ang tigdas?', 'tl');

        $this->assertSame('Ang tigdas ay isang nakahahawang sakit.', $result['answer']);
    }

    public function test_real_no_context_question_still_gets_the_fallback(): void
    {
        $this->fakeModel(null);

        $result = app(RagService::class)->ask('Ano ang kabisera ng Pransya?', 'tl');

        $this->assertStringStartsWith('Wala akong sapat', $result['answer']);
        $this->assertEmpty($result['sections'] ?? []);
    }
}
