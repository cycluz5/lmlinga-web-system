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
 * Once-per-calendar-year Risk Assessment flag on the member view and the
 * Risk Assessment history page.
 */
class RiskAssessmentYearlyFlagTest extends TestCase
{
    use RefreshDatabase;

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

    /**
     * @return array{0: Resident, 1: array{householdNo: string, memberId: string}}
     */
    private function flagResident(string $birthday, string $memberNo): array
    {
        $household = Household::factory()->create(['household_no' => 'HH-901', 'zone' => 'Zone 1']);
        $resident = Resident::factory()->create([
            'household_id' => $household->id,
            'member_no' => $memberNo,
            'first_name' => 'Flag',
            'last_name' => 'Person',
            'birthday' => $birthday,
        ]);

        return [$resident, ['householdNo' => 'HH-901', 'memberId' => $memberNo]];
    }

    public function test_yearly_flag_shows_never_assessed_due_and_assessed_on_member_view_and_history(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());
        [$resident, $params] = $this->flagResident('1985-03-03', 'MB-901');

        foreach ([
            route('household-profiling.members.show', $params),
            route('household-profiling.members.risk-assessment', $params),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('data-ra-yearly-flag="never"', $html);
            $this->assertStringContainsString('Due: never assessed', $html);
        }
        $this->assertStringContainsString('data-hh-member-risk-assessment', $this->get(route('household-profiling.members.show', $params))->getContent());

        RiskAssessment::factory()->create(['resident_id' => $resident->id, 'conducted_at' => '2025-06-01']);
        foreach ([
            route('household-profiling.members.show', $params),
            route('household-profiling.members.risk-assessment', $params),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('data-ra-yearly-flag="due"', $html);
            $this->assertStringContainsString('Due: not yet assessed this year', $html);
        }

        RiskAssessment::factory()->create(['resident_id' => $resident->id, 'conducted_at' => '2026-03-02']);
        foreach ([
            route('household-profiling.members.show', $params),
            route('household-profiling.members.risk-assessment', $params),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('data-ra-yearly-flag="done"', $html);
            $this->assertStringContainsString('Assessed this year', $html);
            $this->assertStringNotContainsString('Due: ', $html);
        }

        $status = RiskAssessmentService::yearlyStatusForResident($resident);
        $this->assertTrue($status['eligible']);
        $this->assertTrue($status['assessedThisYear']);
        $this->assertSame('2026-03-02', $status['lastAssessedAt']);
    }

    public function test_yearly_flag_absent_for_members_under_nineteen(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());
        [$resident, $params] = $this->flagResident('2015-03-03', 'MB-902');

        foreach ([
            route('household-profiling.members.show', $params),
            route('household-profiling.members.risk-assessment', $params),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('data-ra-yearly-flag', $html);
        }

        $this->assertFalse(RiskAssessmentService::yearlyStatusForResident($resident)['eligible']);
    }
}
