<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Resident;
use App\Models\RiskAssessment;
use App\Support\StaffRole;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPendingRiskAssessmentCardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function resident(): Resident
    {
        $household = Household::factory()->create(['household_no' => 'HH-950', 'zone' => 'Zone 1']);

        return Resident::factory()->create([
            'household_id' => $household->id,
            'member_no' => 'MB-950',
            'birthday' => '1985-03-03',
        ]);
    }

    private function cardHtml(): string
    {
        $this->actingAsStaff(StaffRole::BNS);
        $html = $this->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<a[^>]*data-dash-count="pending-risk-assessment"[^>]*>.*?<\/a>/s', $html, $m));

        return $m[0];
    }

    public function test_card_counts_unassessed_resident_and_links_to_pending_view(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());
        $this->resident();

        $card = $this->cardHtml();
        $this->assertStringContainsString('Pending Risk Assessment', $card);
        $this->assertStringContainsString('Residents not yet assessed this year', $card);
        $this->assertMatchesRegularExpression('/lml-dash-count__value">\s*1\s*</', $card);
        $this->assertStringContainsString('view=pending', $card);
        $this->assertStringContainsString('/health-records/risk-assessment', $card);
    }

    public function test_card_is_zero_when_assessed_this_year(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16')->startOfDay());
        $resident = $this->resident();
        RiskAssessment::factory()->create(['resident_id' => $resident->id, 'conducted_at' => '2026-02-01']);

        $this->assertMatchesRegularExpression('/lml-dash-count__value">\s*0\s*</', $this->cardHtml());
    }
}
