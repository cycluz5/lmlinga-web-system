<?php

namespace Tests\Feature;

use App\Support\StaffRole;

use App\Models\Household;
use App\Models\Resident;
use App\Models\ResidentStatus;
use App\Models\RiskAssessment;
use App\Support\HealthRecordsRiskAssessment;
use App\Support\UiRole;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Health Records → Risk Assessment barangay-wide summary.
 */
class HealthRecordsRiskAssessmentTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_risk_assessment_route_resolves(): void
    {
        $this->assertTrue(Route::has('health-records.risk-assessment.index'));

        $route = Route::getRoutes()->getByName('health-records.risk-assessment.index');
        $this->assertNotNull($route);
        $this->assertSame('health-records/risk-assessment', $route->uri());
    }

    public function test_risk_assessment_page_renders_successfully(): void
    {
        $this->actingAsStaff(StaffRole::BNS);
        $response = $this->get(route('health-records.risk-assessment.index'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-lml-hr-risk', $html);
        $this->assertMatchesRegularExpression(
            '/id="lml-hr-risk-heading"[^>]*>\s*Risk Assessment\s*</u',
            $html
        );
        $this->assertStringContainsString('lml-hr-risk__action-row', $html);
        $this->assertStringNotContainsString('lml-hr-risk__title', $html);
        $this->assertStringNotContainsString('lml-hr-risk__description', $html);
        $this->assertStringContainsString(
            'Record and management of risk assessment details for monitoring and tracking health risks.',
            $html
        );
    }

    public function test_summary_cards_render_from_database_counts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());

        $summary = HealthRecordsRiskAssessment::summaryCounts();

        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.risk-assessment.index'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertSame(0, $summary['this_year']);
        $this->assertSame(0, $summary['this_month']);
        $this->assertSame('2026', $summary['this_year_label']);
        $this->assertSame('September 2026', $summary['this_month_label']);
        $this->assertStringContainsString('Total Assessed This Year', $html);
        $this->assertStringContainsString('Total Assessed This Month', $html);
        $this->assertStringNotContainsString('Total Assessed Clients', $html);
        $this->assertMatchesRegularExpression(
            '/data-ra-stat="this-year"[^>]*>\s*0\s*</u',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/data-ra-stat="this-month"[^>]*>\s*0\s*</u',
            $html
        );
    }

    public function test_filter_controls_render(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.risk-assessment.index'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-hr-ra-search', $html);
        $this->assertStringContainsString('placeholder="Search Name"', $html);
        $this->assertStringContainsString('for="lml-hr-ra-search"', $html);
        $this->assertStringContainsString('data-hr-ra-zone', $html);
        $this->assertStringContainsString('>All Zones</option>', $html);
        $this->assertStringContainsString('for="lml-hr-ra-zone"', $html);
        $this->assertStringContainsString('data-hr-ra-year', $html);
        $this->assertStringContainsString('>All Years</option>', $html);
        $this->assertStringContainsString('for="lml-hr-ra-year"', $html);
        $this->assertStringContainsString('data-hr-ra-month', $html);
        $this->assertStringContainsString('>Month</option>', $html);
        $this->assertStringContainsString('for="lml-hr-ra-month"', $html);
        $this->assertStringContainsString('>January</option>', $html);
        $this->assertStringContainsString('>September</option>', $html);
    }

    public function test_empty_database_shows_empty_state_without_demo_names(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.risk-assessment.index'));

        $response->assertOk();
        $html = $response->getContent();

        preg_match_all('/<th scope="col">([^<]+)<\/th>/u', $html, $headerMatches);
        $this->assertSame([
            'Name',
            'Age',
            'Birthday',
            'Date Assessed',
            'BMI',
            'BP',
        ], $headerMatches[1]);

        $this->assertSame([], HealthRecordsRiskAssessment::rows());
        $this->assertStringContainsString('data-hr-ra-empty', $html);
        $this->assertStringContainsString('No risk assessment records are available.', $html);
        $this->assertStringNotContainsString('Kristine Reyes', $html);
        $this->assertStringNotContainsString('Liza M. Evangelista', $html);
        $this->assertStringNotContainsString('Jacob A. Magistrado', $html);
        $this->assertStringNotContainsString('data-hr-ra-row', $html);
    }

    public function test_listing_shows_persisted_risk_assessment_record(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());

        $household = Household::factory()->create(['zone' => 'Zone 2']);
        $resident = Resident::factory()->create([
            'household_id' => $household->id,
            'member_no' => 'MB-501',
            'first_name' => 'Persisted',
            'last_name' => 'Assessed',
            'birthday' => '1990-01-01',
        ]);

        RiskAssessment::factory()->create([
            'resident_id' => $resident->id,
            'conducted_at' => '2026-09-10',
            'tobacco' => 'never',
            'alcohol' => 'never',
            'physical_activity' => 'meets',
            'bp_status' => 'Normal',
            'bmi_label' => 'Normal',
            'family_history' => ['none'],
            'past_medical' => ['none'],
        ]);

        $rows = HealthRecordsRiskAssessment::rows();
        $this->assertCount(1, $rows);
        $this->assertSame('Persisted Assessed', $rows[0]['full_name']);
        $this->assertSame('Normal', $rows[0]['bmi_status']);
        $this->assertSame('2026', $rows[0]['year']);
        $this->assertSame('09', $rows[0]['month']);
        $this->assertSame('Zone 2', $rows[0]['zone']);
        $this->assertNotSame('', (string) ($rows[0]['view_url'] ?? ''));
        $this->assertNotSame('', (string) ($rows[0]['birthday'] ?? ''));
        $this->assertNotSame('', (string) ($rows[0]['date_assessed'] ?? ''));

        $summary = HealthRecordsRiskAssessment::summaryCounts($rows);
        $this->assertSame(1, $summary['this_year']);
        $this->assertSame(1, $summary['this_month']);

        $html = $this->riskAssessmentHtml();
        $this->assertStringContainsString('Persisted Assessed', $html);
        $this->assertStringContainsString('data-hr-ra-row', $html);
        $this->assertStringContainsString('data-has-records="1"', $html);
        $this->assertStringContainsString('lml-hr-risk__name-link', $html);
        $this->assertStringContainsString((string) $rows[0]['view_url'], $html);
        $this->assertStringContainsString((string) $rows[0]['birthday'], $html);
        $this->assertStringContainsString((string) $rows[0]['date_assessed'], $html);
        $this->assertMatchesRegularExpression(
            '/data-ra-stat="this-year"[^>]*>\s*1\s*</u',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/data-ra-stat="this-month"[^>]*>\s*1\s*</u',
            $html
        );
    }

    public function test_summary_counts_only_include_assessments_from_current_year_and_month(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());

        $household = Household::factory()->create(['zone' => 'Zone 1']);

        $thisYearResident = Resident::factory()->create([
            'household_id' => $household->id,
            'first_name' => 'ThisYear',
            'last_name' => 'Client',
            'birthday' => '1988-05-01',
        ]);
        $thisMonthResident = Resident::factory()->create([
            'household_id' => $household->id,
            'first_name' => 'ThisMonth',
            'last_name' => 'Client',
            'birthday' => '1987-04-01',
        ]);
        $priorYearResident = Resident::factory()->create([
            'household_id' => $household->id,
            'first_name' => 'PriorYear',
            'last_name' => 'Client',
            'birthday' => '1985-03-01',
        ]);

        RiskAssessment::factory()->create([
            'resident_id' => $thisYearResident->id,
            'conducted_at' => '2026-03-15',
            'bp_status' => 'Normal',
            'bmi_label' => 'Normal',
        ]);
        RiskAssessment::factory()->create([
            'resident_id' => $thisMonthResident->id,
            'conducted_at' => '2026-09-05',
            'bp_status' => 'Normal',
            'bmi_label' => 'Normal',
        ]);
        RiskAssessment::factory()->create([
            'resident_id' => $priorYearResident->id,
            'conducted_at' => '2025-09-05',
            'bp_status' => 'Normal',
            'bmi_label' => 'Normal',
        ]);

        $summary = HealthRecordsRiskAssessment::summaryCounts();

        $this->assertSame(2, $summary['this_year']);
        $this->assertSame(1, $summary['this_month']);
        $this->assertSame('2026', $summary['this_year_label']);
        $this->assertSame('September 2026', $summary['this_month_label']);
    }

    public function test_export_control_exists_and_add_button_is_absent(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.risk-assessment.index'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringNotContainsString('data-hr-ra-add', $html);
        $this->assertStringContainsString('data-hr-ra-export', $html);
        $this->assertStringContainsString('data-hr-ra-toast', $html);
    }

    public function test_sidebar_risk_assessment_is_real_link_and_active(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.risk-assessment.index'));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertSame('risk-assessment', UiRole::sidebarActiveKey());
        $this->assertStringContainsString(
            'href="'.e(route('health-records.risk-assessment.index')).'"',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/lml-sidebar__sublink--active[^>]*aria-current="page"[^>]*>[\s\S]*>Risk Assessment</u',
            $html
        );
    }

    public function test_summary_counts_match_database_rows(): void
    {
        $rows = HealthRecordsRiskAssessment::rows();
        $summary = HealthRecordsRiskAssessment::summaryCounts($rows);

        $this->assertSame(0, $summary['this_year']);
        $this->assertSame(0, $summary['this_month']);
        $this->assertSame([], HealthRecordsRiskAssessment::years($rows));
    }

    public function test_eligibility_uses_birthday_not_stored_age_field(): void
    {
        $asOf = Carbon::parse('2026-08-11')->startOfDay();

        $this->assertTrue(HealthRecordsRiskAssessment::isEligibleResident([
            'id' => 'SYN-19',
            'birthday' => '2007-08-11',
            'age' => 10,
        ], $asOf));
        $this->assertSame(
            19,
            HealthRecordsRiskAssessment::ageInYears([
                'birthday' => '2007-08-11',
                'age' => 10,
            ], $asOf)
        );

        $this->assertFalse(HealthRecordsRiskAssessment::isEligibleResident([
            'id' => 'SYN-NO-DOB',
            'age' => 40,
        ], $asOf));
        $this->assertNull(HealthRecordsRiskAssessment::ageInYears(['age' => 40], $asOf));
    }

    public function test_dob_boundary_includes_nineteenth_birthday_and_excludes_day_before(): void
    {
        $asOf = Carbon::parse('2026-08-11')->startOfDay();

        $this->assertSame(
            19,
            HealthRecordsRiskAssessment::ageInYears(['birthday' => '2007-08-11'], $asOf)
        );
        $this->assertTrue(HealthRecordsRiskAssessment::isEligibleResident([
            'birthday' => '2007-08-11',
        ], $asOf));

        $this->assertSame(
            18,
            HealthRecordsRiskAssessment::ageInYears(['birthday' => '2007-08-12'], $asOf)
        );
        $this->assertFalse(HealthRecordsRiskAssessment::isEligibleResident([
            'birthday' => '2007-08-12',
        ], $asOf));
    }

    private function riskAssessmentHtml(): string
    {
        $this->actingAsStaff(StaffRole::BHW);
        $response = $this->get(route('health-records.risk-assessment.index'));

        $response->assertOk();

        return $response->getContent();
    }

    public function test_year_and_month_counts_are_distinct_residents_not_assessments(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());

        $household = Household::factory()->create(['zone' => 'Zone 1']);
        $repeat = Resident::factory()->create(['household_id' => $household->id, 'birthday' => '1985-03-03']);
        $single = Resident::factory()->create(['household_id' => $household->id, 'birthday' => '1985-03-03']);

        foreach (['2026-02-01', '2026-09-02', '2026-09-10'] as $date) {
            RiskAssessment::factory()->create(['resident_id' => $repeat->id, 'conducted_at' => $date]);
        }
        RiskAssessment::factory()->create(['resident_id' => $single->id, 'conducted_at' => '2026-04-01']);

        $summary = HealthRecordsRiskAssessment::summaryCounts();
        $this->assertSame(2, $summary['this_year']);
        $this->assertSame(1, $summary['this_month']);

        $html = $this->riskAssessmentHtml();
        $this->assertMatchesRegularExpression('/data-ra-stat="this-year"[^>]*>\s*2\s*</u', $html);
        $this->assertMatchesRegularExpression('/data-ra-stat="this-month"[^>]*>\s*1\s*</u', $html);
    }

    public function test_pending_is_eligible_residents_without_an_assessment_in_the_current_year(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());

        $household = Household::factory()->create(['zone' => 'Zone 2']);
        $sentinel = Household::factory()->create(['household_no' => 'NR-FP', 'zone' => 'Zone 1']);

        $never = Resident::factory()->create([
            'household_id' => $household->id, 'member_no' => 'MB-601',
            'first_name' => 'Never', 'last_name' => 'Assessed', 'birthday' => '1985-03-03',
        ]);
        $lastYear = Resident::factory()->create([
            'household_id' => $household->id, 'member_no' => 'MB-602',
            'first_name' => 'Lastyear', 'last_name' => 'Only', 'birthday' => '1985-03-03',
        ]);
        $thisYear = Resident::factory()->create([
            'household_id' => $household->id, 'member_no' => 'MB-603',
            'first_name' => 'Done', 'last_name' => 'Thisyear', 'birthday' => '1985-03-03',
        ]);
        Resident::factory()->create([
            'household_id' => $household->id, 'member_no' => 'MB-604',
            'first_name' => 'Young', 'last_name' => 'Minor', 'birthday' => '2015-03-03',
        ]);
        Resident::factory()->create([
            'household_id' => $sentinel->id, 'member_no' => 'MB-605',
            'first_name' => 'Sentinel', 'last_name' => 'Member', 'birthday' => '1985-03-03',
        ]);
        $dead = Resident::factory()->create([
            'household_id' => $household->id, 'member_no' => 'MB-606',
            'first_name' => 'Dead', 'last_name' => 'Person', 'birthday' => '1985-03-03',
        ]);
        ResidentStatus::query()->create([
            'household_no' => $household->household_no,
            'member_id' => $dead->member_no,
            'resident_id' => $dead->id,
            'status' => ResidentStatus::STATUS_DECEASED,
            'recorded_at' => now(),
        ]);
        RiskAssessment::factory()->create(['resident_id' => $lastYear->id, 'conducted_at' => '2025-12-31']);
        RiskAssessment::factory()->create(['resident_id' => $thisYear->id, 'conducted_at' => '2026-01-01']);

        $list = HealthRecordsRiskAssessment::pendingResidents();
        $this->assertEqualsCanonicalizing([$never->id, $lastYear->id], array_column($list, 'resident_id'));
        $this->assertSame(2, HealthRecordsRiskAssessment::pendingCount());

        $byId = array_column($list, null, 'resident_id');
        $this->assertSame('Never', $byId[$never->id]['last_assessed']);
        $this->assertSame('2025-12-31', $byId[$lastYear->id]['last_assessed_iso']);

        $html = $this->riskAssessmentHtml();
        $this->assertStringContainsString('Pending This Year', $html);
        $this->assertMatchesRegularExpression('/data-ra-stat="pending"[^>]*>\s*2\s*</u', $html);
        $this->assertStringContainsString('data-hr-ra-pending-toggle', $html);
        $this->assertStringContainsString('aria-pressed="false"', $html);
        $this->assertStringContainsString('data-lml-paginate="hr-ra-pending-row"', $html);
        $this->assertStringContainsString('Start assessment', $html);
        $this->assertStringContainsString('Back to assessed records', $html);
        $this->assertStringContainsString($byId[$never->id]['create_url'], $html);
        $this->assertSame(2, substr_count($html, 'data-hr-ra-pending-row'));
        $this->assertStringNotContainsString('Young Minor', $html);
        $this->assertStringNotContainsString('Sentinel Member', $html);
        $this->assertStringNotContainsString('Dead Person', $html);
    }

    public function test_pending_card_is_usable_without_assessed_records_and_old_panel_is_gone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());

        $household = Household::factory()->create(['zone' => 'Zone 1']);
        Resident::factory()->create(['household_id' => $household->id, 'birthday' => '1985-03-03']);

        $html = $this->riskAssessmentHtml();
        $this->assertStringContainsString('data-hr-ra-pending-toggle', $html);
        $this->assertStringContainsString('data-pending-count="1"', $html);
        $this->assertStringNotContainsString('Not yet assessed', $html);
        $this->assertStringNotContainsString('data-hr-ra-unassessed', $html);
        $this->assertStringNotContainsString('hr-ra-unassessed-row', $html);
        // Initial (assessed) mode keeps its rule: no assessed records => controls disabled.
        $this->assertSame(4, preg_match_all('/data-filter-control\s+disabled aria-disabled="true"/', $html));
    }

    public function test_pending_empty_message_when_everyone_is_assessed_this_year(): void
    {
        $household = Household::factory()->create(['zone' => 'Zone 1']);
        $resident = Resident::factory()->create(['household_id' => $household->id, 'birthday' => '1985-03-03']);
        RiskAssessment::factory()->create(['resident_id' => $resident->id, 'conducted_at' => now()->toDateString()]);

        $this->assertSame(0, HealthRecordsRiskAssessment::pendingCount());
        $html = $this->riskAssessmentHtml();
        $this->assertStringContainsString('Everyone eligible has been assessed this year.', $html);
        $this->assertMatchesRegularExpression('/data-ra-stat="pending"[^>]*>\s*0\s*</u', $html);
    }

    public function test_filters_disabled_without_records_and_enabled_with_records(): void
    {
        $html = $this->riskAssessmentHtml();
        $this->assertSame(4, substr_count($html, 'data-filter-control'));
        $this->assertSame(4, preg_match_all('/data-filter-control\s+disabled aria-disabled="true"/', $html));

        $household = Household::factory()->create(['zone' => 'Zone 1']);
        $resident = Resident::factory()->create(['household_id' => $household->id, 'birthday' => '1985-03-03']);
        RiskAssessment::factory()->create(['resident_id' => $resident->id]);

        $html = $this->riskAssessmentHtml();
        $this->assertSame(4, substr_count($html, 'data-filter-control'));
        $this->assertSame(0, preg_match_all('/data-filter-control\s+disabled/', $html));
    }

    public function test_report_builder_filters_disabled_without_records_and_enabled_with_records(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $html = $this->get(route('health-records.risk-assessment.report-builder'))->assertOk()->getContent();
        $this->assertSame(3, preg_match_all('/data-filter-control disabled aria-disabled="true"/', $html));

        $household = Household::factory()->create(['zone' => 'Zone 1']);
        $resident = Resident::factory()->create(['household_id' => $household->id, 'birthday' => '1985-03-03']);
        RiskAssessment::factory()->create(['resident_id' => $resident->id]);

        $html = $this->get(route('health-records.risk-assessment.report-builder'))->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'data-filter-control'));
        $this->assertSame(0, preg_match_all('/data-filter-control disabled/', $html));
    }
}
