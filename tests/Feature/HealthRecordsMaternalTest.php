<?php

namespace Tests\Feature;

use App\Support\StaffRole;

use App\Models\Household;
use App\Models\MaternalPregnancy;
use App\Models\Resident;
use App\Support\HealthRecordsMaternal;
use App\Support\HealthRecordsNonResidentMaternal;
use App\Support\UiRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Health Records → Maternal Care resident and non-resident listings.
 */
class HealthRecordsMaternalTest extends TestCase
{
    use RefreshDatabase;

    public function test_resident_maternal_route_resolves(): void
    {
        $this->assertTrue(Route::has('health-records.maternal.index'));
        $this->assertFalse(Route::has('health-records.maternal'));

        $route = Route::getRoutes()->getByName('health-records.maternal.index');
        $this->assertNotNull($route);
        $this->assertSame('health-records/maternal', $route->uri());
    }

    public function test_non_resident_maternal_route_resolves(): void
    {
        $this->assertTrue(Route::has('health-records.maternal.non-residents.index'));

        $route = Route::getRoutes()->getByName('health-records.maternal.non-residents.index');
        $this->assertNotNull($route);
        $this->assertSame('health-records/maternal/non-residents', $route->uri());
    }

    public function test_resident_maternal_page_renders(): void
    {
        $this->actingAsStaff(StaffRole::BNS);
        $response = $this->get(route('health-records.maternal.index'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-lml-hr-mc', $html);
        $this->assertMatchesRegularExpression(
            '/id="lml-hr-mc-heading"[^>]*>\s*Maternal Care\s*</u',
            $html
        );
        $this->assertStringNotContainsString('lml-hr-mc__title', $html);
        $this->assertStringNotContainsString('lml-hr-mc__description', $html);
        $this->assertStringNotContainsString('lml-hr-mc__card-icon', $html);
        $this->assertStringContainsString(
            'Record and management of maternal care details for monitoring and tracking maternal health status.',
            $html
        );
        $this->assertStringContainsString('Total Pregnancy Clients', $html);
        $this->assertStringContainsString('Delivered Cases', $html);
        $this->assertStringContainsString('data-mc-delivered-month', $html);
        $this->assertStringNotContainsString('High Risk Pregnancies', $html);
        $this->assertStringNotContainsString('Due for Prenatal Visit', $html);
        $this->assertStringNotContainsString('Incomplete Prenatal', $html);
        $this->assertStringNotContainsString('data-hr-mc-add', $html);
        $this->assertStringContainsString('data-hr-mc-search', $html);
        $this->assertStringContainsString('data-hr-mc-zone', $html);
        $this->assertStringContainsString('data-hr-mc-year', $html);
        $this->assertStringContainsString('data-hr-mc-month', $html);
        $this->assertStringContainsString('>Name</th>', $html);
        $this->assertStringContainsString('>Age</th>', $html);
        $this->assertStringContainsString('Gravida / Parity', $html);
        $this->assertStringContainsString('>Action</th>', $html);
        $this->assertStringNotContainsString('Prenatal Visits', $html);
        $this->assertStringNotContainsString('data-hr-mc-non-residents', $html);
        $this->assertStringNotContainsString('Open Maternal Care Non Residents listing', $html);
    }

    public function test_non_resident_export_trigger_is_marked_empty_only_when_there_are_no_rows(): void
    {
        $this->actingAsStaff(StaffRole::BHW);

        $filled = $this->get(route('health-records.maternal.non-residents.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-hr-mc-export', $filled);
        $this->assertStringNotContainsString('data-export-empty="1"', $filled);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*data-hr-mc-export[^>]*\sdisabled[\s>]/s', $filled);

        $empty = view('pages.health-records.maternal-non-residents', [
            'active' => 'maternal',
            'pageTitle' => 'Maternal Care | Non Residents',
            'rows' => [],
            'barangays' => [],
            'years' => [],
            'totalUnfiltered' => 0,
        ])->render();
        $this->assertMatchesRegularExpression('/<button[^>]*data-hr-mc-export[^>]*data-export-empty="1"[^>]*aria-disabled="true"/s', $empty);
        $this->assertMatchesRegularExpression('/<button[^>]*data-hr-mc-export[^>]*\sdisabled[\s>]/s', $empty);
    }

    public function test_non_resident_maternal_page_renders(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.maternal.non-residents.index'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-lml-hr-mc-mode="non-resident"', $html);
        $this->assertMatchesRegularExpression(
            '/class="lml-topbar__title"[^>]*>\s*Maternal Care \| Non Residents\s*</u',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/id="lml-hr-mc-heading"[^>]*>\s*Maternal Care \| Non Residents\s*</u',
            $html
        );
        $this->assertStringNotContainsString('lml-hr-mc__title', $html);
        $this->assertStringNotContainsString('lml-hr-mc__description', $html);
        $this->assertStringNotContainsString('data-hr-mc-scope-current', $html);
        $this->assertStringNotContainsString('lml-hr-mc__scope-pill', $html);
        $this->assertStringNotContainsString('lml-hr-mc__card-icon', $html);
        $this->assertStringContainsString('data-hr-mc-action-row', $html);
        $this->assertStringContainsString('data-hr-mc-back', $html);
        $this->assertStringContainsString('aria-label="Back to resident Maternal Care listing"', $html);
        $this->assertStringContainsString(
            'href="'.e(route('health-records.maternal.index')).'"',
            $html
        );
        $this->assertStringContainsString('data-hr-mc-add', $html);
        $this->assertStringContainsString(
            'href="'.e(route('health-records.maternal.non-residents.create')).'"',
            $html
        );
        $this->assertStringContainsString('data-hr-mc-export', $html);
        $this->assertStringContainsString('Total Pregnancy Clients', $html);
        $this->assertStringContainsString('Delivered Cases', $html);
        $this->assertStringNotContainsString('High Risk Pregnancies', $html);
        $this->assertStringContainsString('data-hr-mc-barangay', $html);
        $this->assertStringNotContainsString('data-hr-mc-zone', $html);
        $this->assertStringNotContainsString('data-hr-mc-non-residents', $html);
    }

    public function test_empty_resident_listing_shows_empty_state_without_demo_names(): void
    {
        $rows = HealthRecordsMaternal::rows();
        $this->assertSame([], $rows);

        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.maternal.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('No maternal care records are available.', $html);
        $this->assertStringNotContainsString('Rosa Lim', $html);
        $this->assertStringNotContainsString('Maria Santos', $html);
        $this->assertStringNotContainsString('Liza M. Evangelista', $html);
        $this->assertStringNotContainsString('Jacob A. Magistrado', $html);
        $this->assertStringNotContainsString('data-hr-mc-row', $html);
    }

    public function test_listing_shows_persisted_maternal_pregnancy_record(): void
    {
        $household = Household::factory()->create(['zone' => 'Zone 1']);
        $resident = Resident::factory()->create([
            'household_id' => $household->id,
            'first_name' => 'Maternal',
            'last_name' => 'Resident',
            'sex' => 'Female',
            'birthday' => '1994-02-10',
        ]);

        MaternalPregnancy::factory()->create([
            'resident_id' => $resident->id,
            'status' => MaternalPregnancy::STATUS_ACTIVE,
            'registered_at' => '2026-01-05',
            'lmp' => '2025-11-01',
            'gravida' => 1,
            'parity' => 0,
            'edd' => '2026-08-08',
            'prenatal' => [
                'visit_1' => ['date' => '2026-01-10'],
            ],
        ]);

        $rows = HealthRecordsMaternal::rows();
        $this->assertCount(1, $rows);
        $this->assertSame('Maternal Resident', $rows[0]['full_name']);
        $this->assertSame('C', $rows[0]['age_group']);
        $this->assertSame('1-0', $rows[0]['gravida_parity']);

        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.maternal.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('Maternal Resident', $html);
        $this->assertStringContainsString('data-has-records="1"', $html);
    }

    public function test_female_non_resident_appears_and_male_non_resident_is_excluded(): void
    {
        $candidates = HealthRecordsNonResidentMaternal::candidateRecords();
        $candidateNames = array_map(static fn (array $row): string => (string) $row['full_name'], $candidates);
        $this->assertContains('Ramon T. Bautista', $candidateNames);
        $this->assertContains('Maria Santos', $candidateNames);

        $rows = HealthRecordsNonResidentMaternal::rows();
        $names = array_map(static fn (array $row): string => (string) $row['full_name'], $rows);
        $sexes = array_map(static fn (array $row): string => strtolower((string) $row['sex']), $rows);

        $this->assertContains('Ana P. Villanueva', $names);
        $this->assertContains('Hazel D. Cruz', $names);
        $this->assertNotContains('Ramon T. Bautista', $names);
        $this->assertNotContains('Maria Santos', $names);
        $this->assertNotContains('Liza M. Evangelista', $names);

        foreach ($sexes as $sex) {
            $this->assertTrue(HealthRecordsMaternal::isFemaleSex($sex));
        }

        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.maternal.non-residents.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('Ana P. Villanueva', $html);
        $this->assertStringContainsString('Hazel D. Cruz', $html);
        $this->assertStringNotContainsString('Ramon T. Bautista', $html);
        $this->assertStringNotContainsString('Liza M. Evangelista', $html);
    }

    public function test_resident_and_non_resident_populations_remain_separated(): void
    {
        $residentKeys = array_map(
            static fn (array $row): string => (string) $row['key'],
            HealthRecordsMaternal::rows()
        );
        $nonResidentKeys = array_map(
            static fn (array $row): string => (string) $row['key'],
            HealthRecordsNonResidentMaternal::rows()
        );

        $this->assertSame([], array_values(array_intersect($residentKeys, $nonResidentKeys)));

        foreach (HealthRecordsMaternal::rows() as $row) {
            $this->assertSame('resident', $row['population']);
        }
        foreach (HealthRecordsNonResidentMaternal::rows() as $row) {
            $this->assertSame('non-resident', $row['population']);
        }

        $this->actingAsStaff(StaffRole::BHW);
        $residentHtml = $this->get(route('health-records.maternal.index'))
            ->getContent();
        $this->actingAsStaff(StaffRole::BHW);
        $nonResidentHtml = $this->get(route('health-records.maternal.non-residents.index'))
            ->getContent();

        $this->assertStringNotContainsString('Ana P. Villanueva', $residentHtml);
        $this->assertStringContainsString('Ana P. Villanueva', $nonResidentHtml);
        $this->assertStringNotContainsString('Rosa Lim', $nonResidentHtml);
    }

    public function test_resident_listing_does_not_expose_non_residents_navigation(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.maternal.index'));

        $response->assertOk();
        $html = $response->getContent();
        $destination = route('health-records.maternal.non-residents.index');

        $this->assertStringNotContainsString('data-hr-mc-non-residents', $html);
        $this->assertStringNotContainsString('Open Maternal Care Non Residents listing', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/>\s*Non Residents\s*</u',
            $html
        );
        $this->assertStringNotContainsString('href="'.e($destination).'"', $html);
        $this->assertStringContainsString('data-hr-mc-action-row', $html);
        $this->assertStringNotContainsString('data-hr-mc-add', $html);
        $this->assertStringContainsString('data-hr-mc-export', $html);
        $this->assertTrue(Route::has('health-records.maternal.non-residents.index'));
    }

    public function test_resident_listing_rows_have_complete_clinical_values_when_records_exist(): void
    {
        $household = Household::factory()->create(['zone' => 'Zone 4']);
        $resident = Resident::factory()->create([
            'household_id' => $household->id,
            'first_name' => 'Complete',
            'last_name' => 'Clinical',
            'sex' => 'Female',
            'birthday' => '1990-03-01',
        ]);

        MaternalPregnancy::factory()->create([
            'resident_id' => $resident->id,
            'status' => MaternalPregnancy::STATUS_ACTIVE,
            'registered_at' => '2026-02-01',
            'lmp' => '2025-12-01',
            'gravida' => 2,
            'parity' => 1,
            'edd' => '2026-09-07',
            'prenatal' => [
                'visit_1' => ['date' => '2026-02-05'],
                'visit_2' => ['date' => '2026-03-05'],
            ],
            'delivery' => ['delivery_type' => 'VD'],
        ]);

        foreach (HealthRecordsMaternal::rows() as $row) {
            foreach ([
                'full_name',
                'age_group',
                'lmp',
                'gravida_parity',
                'edd',
                'delivery_type',
                'trimester',
                'prenatal_visits',
            ] as $field) {
                $value = trim((string) ($row[$field] ?? ''));
                $this->assertNotSame('', $value, $row['full_name'].' missing '.$field);
            }
        }
    }

    public function test_non_resident_listing_rows_have_complete_clinical_values(): void
    {
        $placeholders = ['', '—', '-', 'N/A', 'n/a'];

        foreach (HealthRecordsNonResidentMaternal::rows() as $row) {
            foreach ([
                'full_name',
                'age_group',
                'lmp',
                'gravida_parity',
                'edd',
                'delivery_type',
                'trimester',
                'prenatal_visits',
            ] as $field) {
                $value = trim((string) ($row[$field] ?? ''));
                $this->assertNotContains(
                    $value,
                    $placeholders,
                    $row['full_name'].' missing '.$field
                );
            }
        }

        $this->actingAsStaff(StaffRole::BHW);
        $html = $this->get(route('health-records.maternal.non-residents.index'))
            ->getContent();

        $this->assertDoesNotMatchRegularExpression(
            '/data-lml-hr-mc-mode="non-resident"[\s\S]*data-hr-mc-tbody[\s\S]*<td class="lml-hr-mc__cell">\s*(?:—|-|N\/A)\s*<\/td>/u',
            $html
        );
    }

    public function test_maternal_sidebar_is_active_on_resident_and_non_resident_pages(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $resident = $this->get(route('health-records.maternal.index'));
        $resident->assertOk();
        $this->assertSame('maternal', UiRole::sidebarActiveKey());
        $residentHtml = $resident->getContent();

        $this->assertMatchesRegularExpression(
            '/id="lml-sidebar-collapse-health-records"[^>]*\bis-open\b/u',
            $residentHtml
        );
        $this->assertMatchesRegularExpression(
            '/lml-sidebar__sublink--active[^>]*aria-current="page"[^>]*>[\s\S]*>Maternal</u',
            $residentHtml
        );
        $this->assertDoesNotMatchRegularExpression(
            '/lml-sidebar__sublink--active[^>]*>[\s\S]*>Family Planning</u',
            $residentHtml
        );
        $this->assertDoesNotMatchRegularExpression(
            '/lml-sidebar__sublink--unavailable[^>]*>[\s\S]*?<span>\s*Maternal\s*<\/span>/u',
            $residentHtml
        );
        $this->assertStringNotContainsString('>Non Residents</span></a>', str_replace("\n", '', $residentHtml));

        $this->actingAsStaff(StaffRole::BHW);
        $nonResident = $this->get(route('health-records.maternal.non-residents.index'));
        $nonResident->assertOk();
        $this->assertSame('maternal', UiRole::sidebarActiveKey());
        $nrHtml = $nonResident->getContent();
        $this->assertMatchesRegularExpression(
            '/lml-sidebar__sublink--active[^>]*aria-current="page"[^>]*>[\s\S]*>Maternal</u',
            $nrHtml
        );
    }

    public function test_remains_independent_of_household_profiling_maternal_care(): void
    {
        $this->assertTrue(Route::has('household-profiling.members.maternal-care.index'));
        $this->assertTrue(Route::has('health-records.maternal.index'));

        $hh = Route::getRoutes()->getByName('household-profiling.members.maternal-care.index');
        $hr = Route::getRoutes()->getByName('health-records.maternal.index');

        $this->assertNotNull($hh);
        $this->assertNotNull($hr);
        $this->assertNotSame($hh->uri(), $hr->uri());
    }

    public function test_non_resident_add_button_reaches_create_page(): void
    {
        $this->assertTrue(Route::has('health-records.maternal.non-residents.create'));
        $this->assertTrue(Route::has('health-records.maternal.non-residents.store'));

        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.maternal.non-residents.index'));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString(
            'href="'.e(route('health-records.maternal.non-residents.create')).'"',
            $html
        );
        $this->assertStringContainsString('data-hr-mc-add', $html);
    }

    public function test_add_non_resident_maternal_page_renders_required_structure(): void
    {
        $this->actingAsStaff(StaffRole::BNS);
        $response = $this->get(route('health-records.maternal.non-residents.create'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('Add Non-Resident Maternal Client', $html);
        $this->assertStringContainsString('Add New Non Resident', $html);
        $this->assertStringContainsString('data-hr-mc-add-banner', $html);
        $this->assertSame(1, substr_count($html, 'data-hr-mc-add-card="personal"'));
        $this->assertSame(1, substr_count($html, 'data-hr-mc-add-card="pregnancy"'));
        $this->assertSame(1, substr_count($html, 'data-hr-mc-add-nutrition'));
        $this->assertMatchesRegularExpression(
            '/data-hr-mc-add-card="pregnancy"[\s\S]*data-hr-mc-add-nutrition[\s\S]*id="lml-hr-mc-weight"/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/data-hr-mc-add-card="personal"[\s\S]*data-hr-mc-add-nutrition[\s\S]*data-hr-mc-add-card="pregnancy"/',
            $html
        );
        $this->assertStringNotContainsString('lml-hr-mc-add__panel', $html);
        $this->assertStringContainsString('data-hr-mc-add-back', $html);
        $this->assertStringContainsString(
            'href="'.e(route('health-records.maternal.non-residents.index')).'"',
            $html
        );
        $this->assertStringNotContainsString('javascript:history.back()', $html);

        $this->assertStringContainsString('id="lml-hr-mc-add-personal-heading"', $html);
        $this->assertSame(1, substr_count(strtolower($html), '>personal information<'));
        $this->assertSame(1, substr_count(strtolower($html), '>pregnancy information<'));
        $this->assertSame(1, substr_count(strtolower($html), '>nutritional assessment<'));
        $this->assertStringContainsString('id="lml-hr-mc-first-name"', $html);
        $this->assertStringContainsString('name="first_name"', $html);
        $this->assertStringContainsString('id="lml-hr-mc-middle-name"', $html);
        $this->assertStringContainsString('name="middle_name"', $html);
        $this->assertStringContainsString('id="lml-hr-mc-last-name"', $html);
        $this->assertStringContainsString('name="last_name"', $html);
        $this->assertStringContainsString('id="lml-hr-mc-birthday"', $html);
        $this->assertStringContainsString('name="birthday"', $html);
        $this->assertStringContainsString('id="lml-hr-mc-status"', $html);
        $this->assertStringContainsString('name="status"', $html);
        $this->assertStringContainsString('Complete Address', $html);
        $this->assertStringContainsString('name="complete_address"', $html);

        $this->assertStringNotContainsString('name="barangay"', $html);
        $this->assertStringNotContainsString('name="municipality"', $html);
        $this->assertStringNotContainsString('name="zone"', $html);
        $this->assertStringNotContainsString('name="sex"', $html);
        $this->assertStringNotContainsString('name="gender"', $html);
        $this->assertDoesNotMatchRegularExpression('/\bfor="[^"]*sex[^"]*"/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<label[^>]*>\s*Sex\s*</i', $html);

        $this->assertStringContainsString('Pregnancy Information', $html);
        $this->assertStringContainsString('Last Menstrual Period', $html);
        $this->assertStringContainsString('name="lmp"', $html);
        $this->assertStringContainsString('name="gravida"', $html);
        $this->assertStringContainsString('name="parity"', $html);
        $this->assertStringContainsString('name="edd"', $html);
        $this->assertStringContainsString('EDD (Expected Date of Delivery)', $html);

        $this->assertStringContainsString('Nutritional Assessment', $html);
        $this->assertStringContainsString('name="weight"', $html);
        $this->assertStringContainsString('name="height"', $html);
        $this->assertStringContainsString('id="lml-hr-mc-bmi"', $html);
        $this->assertMatchesRegularExpression('/id="lml-hr-mc-bmi"[^>]*readonly/i', $html);
        $this->assertStringNotContainsString('name="bmi"', $html);
        $this->assertStringContainsString('Auto calculated', $html);
        $this->assertStringContainsString('name="blood_pressure"', $html);
        $this->assertStringNotContainsString('Auto computed', $html);
        $this->assertStringNotContainsString('lml-hr-mc-add__hint', $html);
        $this->assertStringNotContainsString('lml-hr-mc-weight-hint', $html);
        $this->assertStringNotContainsString('lml-hr-mc-height-hint', $html);
        $this->assertDoesNotMatchRegularExpression('/<p[^>]*>\s*kg\s*</u', $html);
        $this->assertDoesNotMatchRegularExpression('/<p[^>]*>\s*cm\s*</u', $html);

        $this->assertStringContainsString('data-hr-mc-add-cancel', $html);
        $this->assertStringContainsString('data-hr-mc-add-save', $html);
        $this->assertMatchesRegularExpression('/>\s*Cancel\s*</', $html);
        $this->assertMatchesRegularExpression('/>\s*Save\s*</', $html);
    }

    public function test_server_derives_bmi_and_ignores_submitted_bmi(): void
    {
        $this->assertSame(23.4, HealthRecordsNonResidentMaternal::calculateBmi(60, 160));
        $this->assertNull(HealthRecordsNonResidentMaternal::calculateBmi(60, 0));
        $this->assertNull(HealthRecordsNonResidentMaternal::calculateBmi('', 160));

        $payload = $this->validNonResidentMaternalPayload();
        $payload['bmi'] = '99';
        $payload['sex'] = 'Male';
        $payload['gender'] = 'Male';

        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->from(route('health-records.maternal.non-residents.create'))
            ->post(route('health-records.maternal.non-residents.store'), $payload);

        $response->assertRedirect(route('health-records.maternal.non-residents.index'));

        $rows = HealthRecordsNonResidentMaternal::rows();
        $names = array_map(static fn (array $row): string => (string) $row['full_name'], $rows);
        $this->assertContains('Teresa W. Addnrclient', $names);

        $saved = null;
        foreach ($rows as $row) {
            if ($row['full_name'] === 'Teresa W. Addnrclient') {
                $saved = $row;
                break;
            }
        }

        $this->assertNotNull($saved);
        $this->assertTrue(HealthRecordsMaternal::isFemaleSex((string) $saved['sex']));
        $this->assertFalse(HealthRecordsMaternal::isMaleSex((string) $saved['sex']));
        $this->assertSame('Female', $saved['sex']);
        $this->assertEquals(23.4, $saved['bmi']);
        $this->assertNotEquals(99, $saved['bmi']);
        $this->assertSame('non-resident', $saved['population']);
        $this->assertSame(60.0, (float) $saved['weight']);
        $this->assertSame(160.0, (float) $saved['height']);

        $residentNames = array_map(
            static fn (array $row): string => (string) $row['full_name'],
            HealthRecordsMaternal::rows()
        );
        $this->assertNotContains('Teresa W. Addnrclient', $residentNames);

        $listing = $this->get(route('health-records.maternal.non-residents.index'));
        $listing->assertOk();
        $listing->assertSee('Teresa W. Addnrclient', false);

        $residentListing = $this->get(route('health-records.maternal.index'));
        $residentListing->assertOk();
        $residentListing->assertDontSee('Teresa W. Addnrclient', false);
    }

    public function test_cancel_does_not_create_a_non_resident_maternal_client(): void
    {
        $before = count(HealthRecordsNonResidentMaternal::rows());

        $this->actingAsStaff(StaffRole::BHW);
        $this->get(route('health-records.maternal.non-residents.create'))
            ->assertOk();

        $this->assertSame($before, count(HealthRecordsNonResidentMaternal::rows()));

        $listing = $this->get(route('health-records.maternal.non-residents.index'));
        $listing->assertOk();
        $listing->assertDontSee('Teresa W. Addnrclient', false);
    }

    public function test_add_non_resident_maternal_validation_rejects_incomplete_payload(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->from(route('health-records.maternal.non-residents.create'))
            ->post(route('health-records.maternal.non-residents.store'), [
                'first_name' => '',
                'sex' => 'Male',
                'bmi' => '99',
            ]);

        $response->assertRedirect(route('health-records.maternal.non-residents.create'));
        $response->assertSessionHasErrors([
            'first_name',
            'last_name',
            'birthday',
            'status',
            'complete_address',
            'lmp',
            'gravida',
            'parity',
            'weight',
            'height',
            'blood_pressure',
        ]);

        $this->assertSame(0, count(HealthRecordsNonResidentMaternal::sessionCreated()));
    }

    public function test_resident_listing_has_view_action_for_persisted_clients(): void
    {
        $household = Household::factory()->create(['zone' => 'Zone 1']);
        $resident = Resident::factory()->create([
            'household_id' => $household->id,
            'first_name' => 'Viewable',
            'last_name' => 'Client',
            'sex' => 'Female',
            'birthday' => '1994-02-10',
        ]);

        MaternalPregnancy::factory()->create([
            'resident_id' => $resident->id,
            'status' => MaternalPregnancy::STATUS_ACTIVE,
            'registered_at' => '2026-01-05',
            'lmp' => '2025-11-01',
            'gravida' => 1,
            'parity' => 0,
            'edd' => '2026-08-08',
        ]);

        $rows = HealthRecordsMaternal::rows();
        $this->assertCount(1, $rows);
        $viewUrl = (string) ($rows[0]['view_url'] ?? '');
        $this->assertNotSame('', $viewUrl);

        $this->actingAsStaff(StaffRole::BHW);
        $html = $this->get(route('health-records.maternal.index'))
            ->getContent();

        $this->assertStringContainsString('>Action</th>', $html);
        $this->assertStringContainsString('data-hr-mc-view', $html);
        $this->assertStringContainsString($viewUrl, $html);
    }

    public function test_summary_counts_only_include_deliveries_from_current_month(): void
    {
        $household = Household::factory()->create(['zone' => 'Zone 1']);
        $currentMonth = now()->format('Y-m');

        $deliveredResident = Resident::factory()->create([
            'household_id' => $household->id,
            'first_name' => 'Delivered',
            'last_name' => 'ThisMonth',
            'sex' => 'Female',
            'birthday' => '1990-01-01',
        ]);
        MaternalPregnancy::factory()->create([
            'resident_id' => $deliveredResident->id,
            'status' => MaternalPregnancy::STATUS_COMPLETED,
            'registered_at' => $currentMonth.'-01',
            'lmp' => '2025-06-01',
            'gravida' => 1,
            'parity' => 0,
            'edd' => '2026-03-08',
            'delivery' => [
                'delivery_type' => 'VD',
                'datetime' => $currentMonth.'-15T10:00',
            ],
        ]);

        $olderResident = Resident::factory()->create([
            'household_id' => $household->id,
            'first_name' => 'Delivered',
            'last_name' => 'Older',
            'sex' => 'Female',
            'birthday' => '1991-01-01',
        ]);
        MaternalPregnancy::factory()->create([
            'resident_id' => $olderResident->id,
            'status' => MaternalPregnancy::STATUS_COMPLETED,
            'registered_at' => '2024-01-01',
            'lmp' => '2023-06-01',
            'gravida' => 2,
            'parity' => 1,
            'edd' => '2024-03-08',
            'delivery' => [
                'delivery_type' => 'VD',
                'datetime' => '2024-02-10T10:00',
            ],
        ]);

        $summary = HealthRecordsMaternal::summaryCounts(HealthRecordsMaternal::rows());
        $this->assertSame(2, $summary['total']);
        $this->assertSame(1, $summary['delivered']);
        $this->assertSame(HealthRecordsMaternal::currentDeliveredMonthLabel(), $summary['delivered_month_label']);
    }

    public function test_non_resident_listing_has_view_action_for_each_eligible_client(): void
    {
        $this->assertTrue(Route::has('health-records.maternal.non-residents.show'));

        $this->actingAsStaff(StaffRole::BHW);
        $residentListing = $this->get(route('health-records.maternal.index'));
        $residentListing->assertOk();
        $this->assertStringContainsString('>Action</th>', $residentListing->getContent());

        $response = $this->get(route('health-records.maternal.non-residents.index'));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('>Action<', $html);

        $rows = HealthRecordsNonResidentMaternal::rows();
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $url = route('health-records.maternal.non-residents.show', ['clientKey' => $row['key']]);
            $this->assertStringContainsString('href="'.e($url).'"', $html);
            $this->assertStringContainsString('View maternal record for '.$row['full_name'], $html);
        }

        $this->assertStringNotContainsString(
            route('health-records.maternal.non-residents.show', ['clientKey' => 'ramon-t-bautista']),
            $html
        );
        $this->assertStringNotContainsString(
            route('health-records.maternal.non-residents.show', ['clientKey' => 'maria-santos-collision']),
            $html
        );
    }

    public function test_non_resident_individual_page_renders_selected_client_only(): void
    {
        $this->actingAsStaff(StaffRole::BNS);
        $ana = $this->get(route('health-records.maternal.non-residents.show', ['clientKey' => 'ana-p-villanueva']));
        $ana->assertOk();
        $anaHtml = $ana->getContent();
        $this->assertStringContainsString('Ana P. Villanueva', $anaHtml);
        $this->assertMatchesRegularExpression(
            '/class="lml-topbar__title"[^>]*>\s*Maternal Care \| Non Residents\s*</u',
            $anaHtml
        );
        $this->assertStringContainsString(
            'Record and management of maternal care details for monitoring and tracking maternal health status.',
            $anaHtml
        );
        $this->assertStringNotContainsString('Hazel D. Cruz', $anaHtml);
        $this->assertStringContainsString('Female', $anaHtml);
        $this->assertStringContainsString('>28</dd>', $anaHtml);
        $this->assertStringContainsString('03/12/1998', $anaHtml);
        $this->assertStringContainsString('Married', $anaHtml);
        $this->assertStringContainsString('14 Mabini Street, Barangay San Roque, Iriga City, Camarines Sur', $anaHtml);
        $this->assertMatchesRegularExpression(
            '/<dt>Date Birth:<\/dt>\s*<dd>\s*03\/12\/1998\s*<\/dd>/u',
            $anaHtml
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<dt>Date Birth:<\/dt>\s*<dd>\s*(?:—|-|N\/A)\s*<\/dd>/u',
            $anaHtml
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<dt>Status:<\/dt>\s*<dd>\s*(?:—|-|N\/A)\s*<\/dd>/u',
            $anaHtml
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<dt>Address:<\/dt>\s*<dd>\s*(?:—|-|N\/A)\s*<\/dd>/u',
            $anaHtml
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<dt>Age:<\/dt>\s*<dd>\s*(?:—|-|N\/A)\s*<\/dd>/u',
            $anaHtml
        );
        $this->assertStringContainsString('Date Birth:', $anaHtml);
        $this->assertStringContainsString('Pregnancy History', $anaHtml);
        $this->assertStringContainsString('Maternal Care', $anaHtml);
        $this->assertStringContainsString('data-hr-mc-nr-add-record', $anaHtml);
        $this->assertMatchesRegularExpression(
            '/data-hr-mc-nr-add-record[^>]*\bdisabled\b/u',
            $anaHtml
        );
        $this->assertStringContainsString('aria-disabled="true"', $anaHtml);
        $this->assertStringNotContainsString('lml-hr-mc-show__chevron', $anaHtml);
        $this->assertStringContainsString('Active pregnancy', $anaHtml);
        $this->assertStringNotContainsString('lml-hr-mc-show__status-meta', $anaHtml);
        $this->assertStringContainsString('data-hr-mc-show-back', $anaHtml);
        $this->assertStringContainsString(
            'href="'.e(route('health-records.maternal.non-residents.index')).'"',
            $anaHtml
        );
        $this->assertStringNotContainsString('javascript:history.back()', $anaHtml);
        $this->assertStringNotContainsString('household-profiling.members.maternal-care', $anaHtml);
        $this->assertSame('non-resident', HealthRecordsNonResidentMaternal::findEligible('ana-p-villanueva')['population']);

        $hazel = $this->get(route('health-records.maternal.non-residents.show', ['clientKey' => 'hazel-d-cruz']));
        $hazel->assertOk();
        $this->assertStringContainsString('Hazel D. Cruz', $hazel->getContent());
        $this->assertStringNotContainsString('Ana P. Villanueva', $hazel->getContent());
    }

    public function test_non_resident_detail_route_rejects_ineligible_and_resident_keys(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $this->get(route('health-records.maternal.non-residents.show', ['clientKey' => 'ramon-t-bautista']))
            ->assertNotFound();

        $this->get(route('health-records.maternal.non-residents.show', ['clientKey' => 'maria-santos-collision']))
            ->assertNotFound();

        $this->get(route('health-records.maternal.non-residents.show', ['clientKey' => 'MB-002']))
            ->assertNotFound();

        $this->assertNull(HealthRecordsNonResidentMaternal::findEligible('ramon-t-bautista'));
        $this->assertNull(HealthRecordsNonResidentMaternal::findEligible('maria-santos-collision'));
        $this->assertNull(HealthRecordsNonResidentMaternal::findEligible('MB-002'));
    }

    public function test_pregnancy_summary_hides_delivery_type_for_active_pregnancy(): void
    {
        $ana = HealthRecordsNonResidentMaternal::findEligible('ana-p-villanueva');
        $this->assertNotNull($ana);
        $this->assertFalse((bool) $ana['is_delivered']);
        $this->assertSame('CS', $ana['delivery_type']);

        $summary = HealthRecordsNonResidentMaternal::pregnancySummary($ana);
        $this->assertNotNull($summary);
        $this->assertSame('Active pregnancy', $summary['status_label']);
        $this->assertSame('', $summary['delivery_type']);

        $delivered = HealthRecordsNonResidentMaternal::pregnancySummary(array_merge($ana, [
            'is_delivered' => true,
        ]));
        $this->assertSame('Delivered', $delivered['status_label']);
        $this->assertSame('CS', $delivered['delivery_type']);
    }

    public function test_missing_clinical_fields_are_not_fabricated(): void
    {
        $normalize = new \ReflectionMethod(HealthRecordsNonResidentMaternal::class, 'normalizeRecord');
        $normalize->setAccessible(true);
        $row = $normalize->invoke(null, [
            'key' => 'empty-clinical-fixture',
            'full_name' => 'Empty Clinical Fixture',
            'sex' => 'Female',
        ]);

        $this->assertSame('', $row['lmp']);
        $this->assertSame('', $row['gravida_parity']);
        $this->assertSame('', $row['edd']);
        $this->assertSame('', $row['delivery_type']);
        $this->assertSame('', $row['trimester']);
        $this->assertSame('', $row['prenatal_visits']);
        $this->assertNotSame('06-15-25', $row['lmp']);
        $this->assertNotSame('1-0', $row['gravida_parity']);
        $this->assertNotSame('03-22-26', $row['edd']);
        $this->assertNotSame('VD', $row['delivery_type']);
        $this->assertNotSame('2nd', $row['trimester']);
        $this->assertNotSame('2', $row['prenatal_visits']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validNonResidentMaternalPayload(): array
    {
        return [
            'first_name' => 'Teresa',
            'middle_name' => 'W.',
            'last_name' => 'Addnrclient',
            'birthday' => '1995-04-12',
            'status' => 'Married',
            'complete_address' => '12 Mabini St, Barangay San Isidro, Lucena City, Quezon',
            'lmp' => '2026-01-15',
            'gravida' => '2',
            'parity' => '1',
            'edd' => '',
            'weight' => '60',
            'height' => '160',
            'blood_pressure' => '110/70',
        ];
    }
}
