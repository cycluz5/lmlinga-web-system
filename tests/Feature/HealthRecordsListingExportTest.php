<?php

namespace Tests\Feature;

use App\Support\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthRecordsListingExportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<string>
     */
    private function exportRoutes(): array
    {
        return [
            'health-records.child-care.export',
            'health-records.child-care.vitamin-a.export',
            'health-records.child-care.deworming.export',
            'health-records.child-care.operation-timbang.export',
            'health-records.family-planning.export',
            'health-records.family-planning.non-residents.export',
            'health-records.risk-assessment.export',
            'health-records.maternal.export',
            'health-records.maternal.non-residents.export',
            'health-records.death.export',
        ];
    }

    public function test_listing_export_routes_return_pdf(): void
    {
        $this->actingAsStaff(StaffRole::BHW);

        foreach ($this->exportRoutes() as $routeName) {
            $response = $this->get(route($routeName));

            $response->assertOk();
            $response->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $response->getContent(), $routeName);
        }
    }

    public function test_signature_block_appears_once_after_nothing_follows_on_every_export(): void
    {
        $this->actingAsStaff(StaffRole::BHW);

        foreach ($this->exportRoutes() as $routeName) {
            $content = $this->get(route($routeName))->getContent();

            $this->assertStringContainsString('Prepared by:', $content, $routeName.' missing Prepared by:');
            foreach (['Noted by:', 'Approved by:'] as $needle) {
                $this->assertStringNotContainsString($needle, $content, $routeName.' must not print '.$needle.' by default');
            }

            if ($routeName !== 'health-records.child-care.vitamin-a.export') {
                $this->assertSame(1, substr_count($content, 'Prepared by:'), $routeName.' block must appear exactly once');
                $this->assertGreaterThan(
                    strpos($content, 'Nothing follows'),
                    strpos($content, 'Prepared by:'),
                    $routeName.' block must follow the end-of-report line'
                );
            }
        }
    }

    public function test_configured_prepared_by_is_printed_in_child_care_export(): void
    {
        config([
            'lmlinga.signatories.prepared_by.name' => 'Test Prepared Person',
            'lmlinga.signatories.prepared_by.designation' => 'Test Designation',
        ]);
        $this->actingAsStaff(StaffRole::BHW);

        $content = $this->get(route('health-records.child-care.export'))->getContent();

        $this->assertStringContainsString('TEST PREPARED PERSON', $content);
        $this->assertStringContainsString('Test Designation', $content);
    }

    public function test_query_signatory_list_replaces_the_default_block_in_export(): void
    {
        $this->actingAsStaff(StaffRole::BHW);

        $content = $this->get(route('health-records.child-care.export', [
            'signatories' => [[
                'label' => 'Reviewed by:',
                'name' => 'Test Name',
                'designation' => 'Test Position',
            ]],
        ]))->getContent();

        $this->assertStringContainsString('Reviewed by:', $content);
        $this->assertStringContainsString('TEST NAME', $content);
        $this->assertStringContainsString('Test Position', $content);
        $this->assertStringNotContainsString('Prepared by:', $content);
        $this->assertStringNotContainsString('Noted by:', $content);
    }

    public function test_custom_signatory_list_prints_every_label_once_after_nothing_follows(): void
    {
        $this->actingAsStaff(StaffRole::BHW);
        $query = 'signatories[0][label]=Prepared by:&signatories[1][label]=Noted by:&signatories[1][same_line]=1'
            .'&signatories[1][align]=right&signatories[2][label]=Reviewed by:';

        foreach ($this->exportRoutes() as $routeName) {
            $content = $this->get(route($routeName).'?'.$query)->getContent();

            foreach (['Prepared by:', 'Noted by:', 'Reviewed by:'] as $label) {
                $this->assertSame(1, substr_count($content, $label), $routeName.' '.$label);
            }
            if ($routeName !== 'health-records.child-care.vitamin-a.export') {
                $this->assertGreaterThan(strpos($content, 'Nothing follows'), strpos($content, 'Prepared by:'), $routeName);
            }
        }
    }

    public function test_report_builder_pages_render_signatory_fields_and_export_marker(): void
    {
        $this->actingAsStaff(StaffRole::BHW);

        foreach (['health-records.child-care.report-builder', 'health-records.family-planning.report-builder'] as $routeName) {
            $this->get(route($routeName))
                ->assertOk()
                ->assertSee('Signatories on the printed report', false)
                ->assertSee('data-signatory-field', false)
                ->assertSee('data-signatory-add="noted_by"', false)
                ->assertSee('data-signatory-add="approved_by"', false)
                ->assertSee('Same line as previous', false)
                ->assertSee('data-signatory-export', false)
                ->assertSee('Leave Name or Position empty', false);
        }
    }

    public function test_child_care_listing_exposes_export_url(): void
    {
        $this->actingAsStaff(StaffRole::BNS);

        $this->get(route('health-records.child-care.index'))
            ->assertOk()
            ->assertSee(route('health-records.child-care.report-builder'), false);
    }
}
