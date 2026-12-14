<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Resident;
use App\Models\RiskAssessment;
use App\Support\RiskAssessmentService;
use App\Support\StaffRole;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Risk Assessment: nothing is saved when nothing was entered (create) or
 * modified (section edit).
 */
class RiskAssessmentNoDataSaveTest extends TestCase
{
    use RefreshDatabase;

    private const NO_DATA = 'Risk assessment was not saved because no data was entered.';

    private const NO_CHANGES = 'No changes were made, so nothing was saved.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsStaff(StaffRole::BHW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function resident(): Resident
    {
        $household = Household::factory()->create(['household_no' => 'HH-905', 'zone' => 'Zone 1']);

        return Resident::factory()->create([
            'household_id' => $household->id,
            'member_no' => 'MB-905',
            'first_name' => 'Nodata',
            'last_name' => 'Person',
            'birthday' => '1985-03-03',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function params(): array
    {
        return ['householdNo' => 'HH-905', 'memberId' => 'MB-905'];
    }

    private function createUrl(): string
    {
        return route('household-profiling.members.risk-assessment.create', $this->params());
    }

    private function storeUrl(): string
    {
        return route('household-profiling.members.risk-assessment.store', $this->params());
    }

    private function sectionUrl(string $assessmentNo, string $section): string
    {
        return route('household-profiling.members.risk-assessment.section.update', $this->params() + [
            'assessmentId' => $assessmentNo,
            'section' => $section,
        ]);
    }

    public function test_empty_create_saves_nothing_and_shows_the_message_on_the_form(): void
    {
        $this->resident();

        $this->from($this->createUrl())->post($this->storeUrl(), [
            'red_flags' => [], 'tobacco' => '', 'height_cm' => ' ', 'bmi' => '22.0', 'bp_status' => 'Normal',
            'red_flags_others' => '   ',
        ])
            ->assertRedirect($this->createUrl())
            ->assertSessionHasErrors(['assessment' => self::NO_DATA]);

        $this->assertSame(0, RiskAssessment::query()->count());

        $this->get($this->createUrl())->assertOk()
            ->assertSee(self::NO_DATA)
            ->assertSee('role="alert"', false);
    }

    public function test_create_with_only_none_ticked_saves(): void
    {
        $this->resident();

        $this->post($this->storeUrl(), ['red_flags' => ['none'], 'acknowledge_incomplete' => 1])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(1, RiskAssessment::query()->count());
        $this->assertSame(['none'], RiskAssessment::query()->first()->red_flags);
    }

    public function test_create_with_only_a_height_saves(): void
    {
        $this->resident();

        $this->post($this->storeUrl(), ['height_cm' => '170', 'acknowledge_incomplete' => 1])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(1, RiskAssessment::query()->count());
    }

    public function test_payload_has_data_definition(): void
    {
        $this->assertFalse(RiskAssessmentService::payloadHasData([]));
        $this->assertFalse(RiskAssessmentService::payloadHasData([
            'red_flags' => [], 'tobacco' => '', 'dietary' => '', 'systolic' => ' ',
            'visual_no_screening' => false, 'visual_blurred' => false, 'visual_blurred_note' => '',
            'family_history_others' => null, 'bmi' => '21.0', 'bp_status' => 'Normal',
        ]));
        $this->assertTrue(RiskAssessmentService::payloadHasData(['past_medical' => ['none']]));
        $this->assertTrue(RiskAssessmentService::payloadHasData(['dietary' => 'yes']));
        $this->assertTrue(RiskAssessmentService::payloadHasData(['visual_blurred' => true]));
        $this->assertTrue(RiskAssessmentService::payloadHasData(['visual_blurred_note' => 'x']));
        $this->assertTrue(RiskAssessmentService::payloadHasData(['past_medical_others' => 'Goiter']));
    }

    public function test_partial_create_without_acknowledgement_is_not_saved_and_flashes_empty_sections(): void
    {
        $this->resident();

        $this->from($this->createUrl())->post($this->storeUrl(), [
            'red_flags' => ['none'], 'tobacco' => 'never',
        ])
            ->assertRedirect($this->createUrl())
            ->assertSessionHasNoErrors()
            ->assertSessionHas('incomplete_step', 2)
            ->assertSessionHas('incomplete_sections', fn (array $rows): bool => array_column($rows, 'label') === [
                'Past Medical History', 'Family History', 'Physical Measurements & Clinical Screening',
            ] && array_column($rows, 'key') === ['past_medical', 'family_history', 'physical']);

        $this->assertSame(0, RiskAssessment::query()->count());

        $this->get($this->createUrl())->assertOk()
            ->assertSee('Some sections are empty:')
            ->assertSee('Save anyway');
    }

    public function test_partial_create_with_acknowledgement_saves_and_does_not_store_the_flag(): void
    {
        $this->resident();

        $this->post($this->storeUrl(), [
            'red_flags' => ['none'], 'tobacco' => 'never', 'acknowledge_incomplete' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('incomplete_sections');

        $this->assertSame(1, RiskAssessment::query()->count());
        $this->assertArrayNotHasKey('acknowledge_incomplete', RiskAssessment::query()->first()->getAttributes());
    }

    public function test_fully_filled_create_saves_without_acknowledgement(): void
    {
        $this->resident();

        $this->post($this->storeUrl(), [
            'red_flags' => ['none'], 'past_medical' => ['none'], 'family_history' => ['none'],
            'tobacco' => 'never', 'height_cm' => '165',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('incomplete_sections');

        $this->assertSame(1, RiskAssessment::query()->count());
    }

    public function test_all_empty_create_with_acknowledgement_is_still_blocked(): void
    {
        $this->resident();

        $this->from($this->createUrl())->post($this->storeUrl(), ['acknowledge_incomplete' => 1])
            ->assertSessionHasErrors(['assessment' => self::NO_DATA]);

        $this->assertSame(0, RiskAssessment::query()->count());
    }

    public function test_empty_sections_definition(): void
    {
        $all = ['red_flags', 'past_medical', 'family_history', 'lifestyle', 'physical'];

        $this->assertSame($all, RiskAssessmentService::emptySections([]));
        $this->assertSame($all, RiskAssessmentService::emptySections([
            'red_flags' => [], 'tobacco' => '', 'height_cm' => ' ', 'bmi' => '22', 'bp_status' => 'Normal',
            'visual_blurred' => false,
        ]));
        $this->assertSame(['past_medical', 'family_history', 'lifestyle', 'physical'],
            RiskAssessmentService::emptySections(['red_flags' => ['none']]));
        $this->assertSame(['red_flags', 'family_history', 'lifestyle', 'physical'],
            RiskAssessmentService::emptySections(['past_medical_others' => 'Goiter']));
        $this->assertNotContains('lifestyle', RiskAssessmentService::emptySections(['physical_activity' => 'yes']));
        foreach (['height_cm', 'weight_kg', 'waist_cm', 'systolic', 'diastolic', 'visual_no_screening', 'visual_blurred_note'] as $key) {
            $this->assertNotContains('physical', RiskAssessmentService::emptySections([$key => '1']), $key);
        }
        $this->assertSame([], RiskAssessmentService::emptySections([
            'red_flags' => ['none'], 'past_medical' => ['none'], 'family_history' => ['none'],
            'dietary' => 'no', 'diastolic' => '80',
        ]));
    }

    public function test_section_update_with_identical_values_saves_nothing(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-01 08:00:00'));
        $resident = $this->resident();
        $assessment = RiskAssessment::factory()->create([
            'resident_id' => $resident->id,
            'assessment_no' => 'RA-001',
            'conducted_at' => '2026-03-01',
            'red_flags' => ['chest_pain', 'others'],
            'red_flags_others' => 'Dizzy',
            'tobacco' => 'never',
            'height_cm' => 165,
        ]);
        $before = $assessment->fresh()->updated_at->toDateTimeString();

        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00'));
        $section = route('household-profiling.members.risk-assessment.section', $this->params() + [
            'assessmentId' => 'RA-001', 'section' => 'red-flags',
        ]);

        // Same set, different order, padded text.
        $this->put($this->sectionUrl('RA-001', 'red-flags'), [
            'red_flags' => ['others', 'chest_pain'],
            'red_flags_others' => '  Dizzy ',
        ])->assertRedirect($section)->assertSessionHas('status', self::NO_CHANGES);

        // Lifestyle with same values.
        $this->put($this->sectionUrl('RA-001', 'lifestyle'), [
            'tobacco' => 'never', 'alcohol' => 'never', 'dietary' => 'yes', 'physical_activity' => 'yes',
        ])->assertSessionHas('status', self::NO_CHANGES);

        // Physical with the same numbers (formatted differently).
        $this->put($this->sectionUrl('RA-001', 'physical'), [
            'height_cm' => '165.0', 'weight_kg' => '58', 'waist_cm' => '72',
            'systolic' => '120', 'diastolic' => '80',
        ])->assertSessionHas('status', self::NO_CHANGES);

        $this->assertSame($before, $assessment->fresh()->updated_at->toDateTimeString());
    }

    public function test_section_update_with_changed_values_saves(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-01 08:00:00'));
        $resident = $this->resident();
        $assessment = RiskAssessment::factory()->create([
            'resident_id' => $resident->id,
            'assessment_no' => 'RA-001',
            'conducted_at' => '2026-03-01',
            'red_flags' => ['chest_pain'],
        ]);

        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00'));
        $this->put($this->sectionUrl('RA-001', 'red-flags'), ['red_flags' => ['chest_pain', 'seizure']])
            ->assertSessionHas('status', 'Risk assessment section saved.');

        $fresh = $assessment->fresh();
        $this->assertEqualsCanonicalizing(['chest_pain', 'seizure'], $fresh->red_flags);
        $this->assertSame('2026-09-01 10:00:00', $fresh->updated_at->toDateTimeString());
    }

    public function test_section_cleared_completely_counts_as_a_change_and_saves(): void
    {
        $resident = $this->resident();
        $assessment = RiskAssessment::factory()->create([
            'resident_id' => $resident->id,
            'assessment_no' => 'RA-001',
            'red_flags' => ['chest_pain'],
        ]);

        $this->put($this->sectionUrl('RA-001', 'red-flags'), [])
            ->assertSessionHas('status', 'Risk assessment section saved.');

        $this->assertEmpty($assessment->fresh()->red_flags ?? []);
    }

    public function test_section_payload_differs_normalizes_values(): void
    {
        $current = [
            'red_flags' => ['a', 'b'], 'red_flags_others' => '',
            'family_history' => ['others'], 'family_history_others' => 'Asthma',
            'height_cm' => '165', 'tobacco' => 'never',
        ];

        $this->assertFalse(RiskAssessmentService::sectionPayloadDiffers($current, [
            'red_flags' => ['b', 'a', ' a '], 'red_flags_others' => ' ',
            'family_history_others' => ' Asthma ', 'family_history' => ['others'],
            'height_cm' => '165.00', 'tobacco' => ' never ', 'bmi' => '99', 'bp_status' => 'X',
        ]));
        $this->assertTrue(RiskAssessmentService::sectionPayloadDiffers($current, ['red_flags' => ['a']]));
        $this->assertTrue(RiskAssessmentService::sectionPayloadDiffers($current, ['height_cm' => '166']));
        $this->assertTrue(RiskAssessmentService::sectionPayloadDiffers($current, ['tobacco' => '']));
        $this->assertTrue(RiskAssessmentService::sectionPayloadDiffers($current, [
            'family_history' => ['others'], 'family_history_others' => 'Asthma, gout',
        ]));
    }
}
