<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\HouseholdEnvironmentalProfile;
use App\Models\Resident;
use App\Support\HouseholdNumberAlias;
use App\Support\Offline\OfflineFieldHasher;
use App\Support\Offline\OfflineOperationType;
use App\Support\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InteractsWithOfflineSync;
use Tests\TestCase;

/**
 * A household number can be corrected on the online edit form; the old
 * number keeps redirecting (GET) to the household.
 */
class HouseholdNumberCorrectionTest extends TestCase
{
    use InteractsWithOfflineSync;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsStaff(StaffRole::BHW);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'zone' => 'Zone 2',
            'date_registered' => '2026-01-15',
            'accomplished_by' => 'Maria BHW',
        ], $overrides);
    }

    private function household(string $no = '005'): Household
    {
        return Household::factory()->create(['household_no' => $no, 'zone' => 'Zone 1']);
    }

    private function update(string $from, array $overrides = [])
    {
        return $this->from(route('household-profiling.edit', ['householdNo' => $from]))
            ->put(route('household-profiling.update', ['householdNo' => $from]), $this->payload($overrides));
    }

    public function test_edit_can_change_household_no(): void
    {
        $household = $this->household('005');
        $key = $household->getKey();

        $this->update('005', ['household_no' => '050'])
            ->assertRedirect(route('household-profiling.view', ['householdNo' => '050']))
            ->assertSessionHas('status', 'Household number corrected to 050.');

        $household->refresh();
        $this->assertSame('050', $household->household_no);
        $this->assertSame($key, $household->getKey());

        $this->get(route('household-profiling.view', ['householdNo' => '050']))
            ->assertOk()
            ->assertSee('data-household-no="050"', false);
        $this->get(route('household-profiling.index'))
            ->assertOk()
            ->assertSee('data-household-no="050"', false)
            ->assertDontSee('data-household-no="005"', false);
    }

    public function test_edit_form_offers_editable_number_and_confirmation(): void
    {
        $this->household('005');

        $this->get(route('household-profiling.edit', ['householdNo' => '005']))
            ->assertOk()
            ->assertSee('name="household_no"', false)
            ->assertSee('data-original-no="005"', false)
            ->assertSee('data-hh-save-modal', false)
            ->assertSee('Save household changes?', false)
            ->assertSeeInOrder(['name="latitude"', 'readonly'], false)
            ->assertSeeInOrder(['name="date_registered"', 'readonly'], false);
    }

    public function test_unchanged_number_is_accepted(): void
    {
        $this->household('005');

        $this->update('005', ['household_no' => '005', 'zone' => 'Zone 4'])
            ->assertRedirect(route('household-profiling.view', ['householdNo' => '005']))
            ->assertSessionHas('status', 'Household updated successfully.');

        $this->assertSame('Zone 4', Household::query()->where('household_no', '005')->firstOrFail()->zone);
        $this->assertSame(0, DB::table('household_number_aliases')->count());
    }

    public function test_unchanged_legacy_hh_number_is_accepted_as_is(): void
    {
        $this->household('HH-810');

        $this->update('HH-810', ['household_no' => 'HH-810', 'zone' => 'Zone 5'])
            ->assertSessionHasNoErrors();

        $household = Household::query()->where('household_no', 'HH-810')->firstOrFail();
        $this->assertSame('Zone 5', $household->zone);
    }

    public function test_omitted_number_leaves_it_unchanged(): void
    {
        $household = $this->household('HH-810');

        $this->update('HH-810', ['zone' => 'Zone 5'])
            ->assertRedirect(route('household-profiling.view', ['householdNo' => 'HH-810']));

        $this->assertSame('HH-810', $household->fresh()->household_no);
    }

    public function test_exact_duplicate_is_rejected(): void
    {
        $this->household('005');
        $this->household('050');

        $this->update('005', ['household_no' => '050'])
            ->assertRedirect(route('household-profiling.edit', ['householdNo' => '005']))
            ->assertSessionHasErrors(['household_no' => 'This household number is already registered.']);

        $this->assertSame(1, Household::query()->where('household_no', '005')->count());
    }

    public function test_hh_prefixed_variant_duplicate_is_rejected(): void
    {
        $this->household('005');
        $this->household('HH-050');

        $this->update('005', ['household_no' => '050'])
            ->assertSessionHasErrors(['household_no' => 'This household number is already registered.']);

        $this->assertSame('005', Household::query()->where('household_no', '005')->firstOrFail()->household_no);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidNumbers(): array
    {
        return [
            'too_short' => ['12'],
            'too_long' => ['1210'],
            'letters' => ['12A'],
            'hh_prefix' => ['HH-121'],
            'sentinel' => ['NR-FP'],
        ];
    }

    #[DataProvider('invalidNumbers')]
    public function test_bad_format_and_sentinel_are_rejected(string $invalid): void
    {
        $this->household('005');

        $this->update('005', ['household_no' => $invalid])
            ->assertSessionHasErrors('household_no');

        $this->assertSame(1, Household::query()->where('household_no', '005')->count());
    }

    public function test_blank_number_is_rejected(): void
    {
        $this->household('005');

        $this->update('005', ['household_no' => ''])
            ->assertSessionHasErrors('household_no');

        $this->assertSame(1, Household::query()->where('household_no', '005')->count());
    }

    public function test_members_coordinates_and_environmental_profile_stay_attached(): void
    {
        $household = Household::factory()->create([
            'household_no' => '005',
            'zone' => 'Zone 1',
            'latitude' => '13.38110000',
            'longitude' => '123.43060000',
        ]);
        $resident = Resident::factory()->create([
            'household_id' => $household->getKey(),
            'member_no' => 'MB-005',
            'relation' => 'Head',
        ]);
        HouseholdEnvironmentalProfile::query()->create([
            'household_id' => $household->getKey(),
            'household_type' => 'NHTS',
            'completed_step' => 0,
        ]);

        // No coordinates in the payload: they must be preserved.
        $this->update('005', ['household_no' => '050'])->assertSessionHasNoErrors();

        $household->refresh();
        $this->assertSame('050', $household->household_no);
        $this->assertSame('13.38110000', (string) $household->latitude);
        $this->assertSame('123.43060000', (string) $household->longitude);
        $this->assertSame((int) $household->getKey(), (int) $resident->fresh()->household_id);
        $this->assertSame(1, $household->residents()->count());
        $this->assertNotNull($household->environmentalProfile);
        $this->assertSame('MB-005', $resident->fresh()->member_no);
    }

    public function test_legacy_text_copies_follow_the_new_number(): void
    {
        if (! Schema::hasTable('death_requests') || ! Schema::hasTable('resident_statuses')) {
            $this->markTestSkipped('Legacy death_requests / resident_statuses layout not present.');
        }

        $this->household('005');
        $now = now();

        $deathId = DB::table('death_requests')->insertGetId([
            'household_no' => '005',
            'member_id' => 'MB-005',
            'resident_name' => 'Sample Person',
            'household_display_no' => '005',
            'cause_of_death' => 'Natural',
            'date_of_death' => '2026-01-01',
            'certificate_no' => 'C-1',
            'certificate_disk' => 'death_certificates',
            'certificate_path' => '005/MB-005/1/file.pdf',
            'certificate_original_name' => 'file.pdf',
            'certificate_mime' => 'application/pdf',
            'certificate_size' => 10,
            'certificate_extension' => 'pdf',
            'status' => 'approved',
            'submitted_by_name' => 'Staff',
            'submitted_by_role' => 'bhw',
            'submitted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('resident_statuses')->insert([
            'household_no' => '005',
            'member_id' => 'MB-005',
            'status' => 'deceased',
            'death_request_id' => $deathId,
            'recorded_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->update('005', ['household_no' => '050'])->assertSessionHasNoErrors();

        $death = DB::table('death_requests')->where('id', $deathId)->first();
        $this->assertSame('050', $death->household_no);
        $this->assertSame('050', $death->household_display_no);
        // Stored file path is read from the row and must not change.
        $this->assertSame('005/MB-005/1/file.pdf', $death->certificate_path);
        $this->assertSame('050', DB::table('resident_statuses')->value('household_no'));
    }

    public function test_old_url_redirects_on_get_and_head_but_not_other_methods(): void
    {
        $this->household('005');
        $this->update('005', ['household_no' => '050'])->assertSessionHasNoErrors();

        $this->get(route('household-profiling.view', ['householdNo' => '005']))
            ->assertRedirect(route('household-profiling.view', ['householdNo' => '050']));
        $this->get(route('household-profiling.edit', ['householdNo' => '005']))
            ->assertRedirect(route('household-profiling.edit', ['householdNo' => '050']));
        $this->call('HEAD', route('household-profiling.view', ['householdNo' => '005']))
            ->assertRedirect(route('household-profiling.view', ['householdNo' => '050']));

        $this->put(route('household-profiling.update', ['householdNo' => '005']), $this->payload())
            ->assertNotFound();
    }

    public function test_unknown_number_still_renders_not_found_without_redirect(): void
    {
        $this->get(route('household-profiling.edit', ['householdNo' => '777']))
            ->assertOk()
            ->assertSee('Household not found', false);
    }

    public function test_old_number_reused_by_a_new_household_drops_the_alias(): void
    {
        $first = $this->household('005');
        $this->update('005', ['household_no' => '050'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('household_number_aliases')->count());

        $this->post(route('household-profiling.store'), $this->payload([
            'household_no' => '005',
            'latitude' => '7.12345678',
            'longitude' => '125.12345678',
        ]))->assertRedirect();

        $this->assertSame(0, DB::table('household_number_aliases')->count());

        $reused = Household::query()->where('household_no', '005')->firstOrFail();
        $this->assertNotSame($first->getKey(), $reused->getKey());
        $this->get(route('household-profiling.view', ['householdNo' => '005']))
            ->assertOk()
            ->assertSee('data-household-no="005"', false);
    }

    public function test_renaming_back_to_an_alias_drops_it(): void
    {
        $this->household('005');
        $this->update('005', ['household_no' => '050'])->assertSessionHasNoErrors();
        $this->update('050', ['household_no' => '005'])->assertSessionHasNoErrors();

        $this->assertNull(HouseholdNumberAlias::currentNumberFor('005'));
        $this->assertSame('005', HouseholdNumberAlias::currentNumberFor('050'));
        $this->get(route('household-profiling.view', ['householdNo' => '005']))->assertOk();
    }

    public function test_double_rename_keeps_the_first_alias_working(): void
    {
        $this->household('005');
        $this->update('005', ['household_no' => '050'])->assertSessionHasNoErrors();
        $this->update('050', ['household_no' => '060'])->assertSessionHasNoErrors();

        $this->get(route('household-profiling.view', ['householdNo' => '005']))
            ->assertRedirect(route('household-profiling.view', ['householdNo' => '060']));
        $this->get(route('household-profiling.view', ['householdNo' => '050']))
            ->assertRedirect(route('household-profiling.view', ['householdNo' => '060']));
    }

    public function test_offline_household_update_with_household_no_is_still_rejected(): void
    {
        $this->actingAsFieldStaff();
        $household = $this->household('005');

        $response = $this->postOfflineSync($this->offlineEnvelope(
            OfflineOperationType::HOUSEHOLD_UPDATE,
            $this->householdUpdatePayload($household, ['household_no' => '050']),
            ['parent_server' => ['household_id' => $household->getKey()]],
        ));

        $response->assertStatus(422);
        $this->assertSame('005', $household->fresh()->household_no);
        $this->assertNoAppliedReceipt();
    }

    public function test_offline_queued_update_with_old_number_only_finds_the_household(): void
    {
        $this->actingAsFieldStaff();
        $household = $this->household('005');
        $this->update('005', ['household_no' => '050'])->assertSessionHasNoErrors();

        $response = $this->postOfflineSync($this->offlineEnvelope(
            OfflineOperationType::HOUSEHOLD_UPDATE,
            $this->householdUpdatePayload($household->fresh(), ['zone' => 'Zone 4']),
            [
                'parent_server' => ['household_no' => '005'],
                'base_snapshot' => ['field_hash' => OfflineFieldHasher::household($household->fresh())],
            ],
        ));

        $response->assertOk();
        $this->assertSame('Zone 4', (string) $household->fresh()->zone);
    }
}
