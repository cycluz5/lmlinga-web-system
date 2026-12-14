<?php

namespace Tests\Feature;

use App\Support\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The main "Export Data" button on each resident listing page is inert and gray
 * when the listing has no records, and works as before when it has records.
 */
class ListingExportEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> route name, marker, element
     */
    public static function listings(): array
    {
        return [
            'maternal' => ['health-records.maternal.index', 'data-hr-mc-export', 'button'],
            'child care' => ['health-records.child-care.index', 'data-hr-cc-export', 'button'],
            'deworming' => ['health-records.child-care.deworming', 'data-hr-dw-export', 'button'],
            'operation timbang' => ['health-records.child-care.operation-timbang', 'data-hr-ot-export', 'button'],
            'vitamin a' => ['health-records.child-care.vitamin-a', 'data-hr-va-export', 'button'],
            'risk assessment' => ['health-records.risk-assessment.index', 'data-hr-ra-export', 'button'],
            'family planning' => ['health-records.family-planning.index', 'data-hr-fp-export', 'button'],
            'death' => ['health-records.death.index', 'data-hr-death-export', 'a'],
            'household profiling' => ['household-profiling.index', 'data-hh-export', 'button'],
            'environmental health' => ['environmental-health.index', 'data-eh-list-export', 'a'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listings')]
    public function test_empty_listing_renders_an_inert_export_button(string $route, string $marker, string $tag): void
    {
        $this->actingAsStaff(StaffRole::BHW);

        $html = $this->get(route($route))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<'.$tag.'\b[^>]*\b'.$marker.'\b[^>]*>/s', $html, $m), 'trigger tag not found');
        $open = $m[0];
        $this->assertStringContainsString('data-export-trigger', $open);
        $this->assertStringContainsString('data-export-empty="1"', $open);
        $this->assertStringContainsString('aria-disabled="true"', $open);
        if ($tag === 'button') {
            $this->assertMatchesRegularExpression('/\sdisabled[\s>]/', $open);
        } else {
            $this->assertDoesNotMatchRegularExpression('/\shref=/', $open);
            $this->assertMatchesRegularExpression('/data-export-href="[^"]+"/', $open);
            $this->assertStringContainsString('tabindex="-1"', $open);
        }
    }

    public function test_listings_with_records_keep_the_export_button_enabled(): void
    {
        $this->actingAsStaff(StaffRole::BHW);

        $cases = [
            ['pages.health-records.maternal', 'data-hr-mc-export', 'button', ['totalUnfiltered' => 1]],
            ['pages.health-records.child-care', 'data-hr-cc-export', 'button', ['totalUnfiltered' => 1]],
            ['pages.health-records.family-planning', 'data-hr-fp-export', 'button', ['totalUnfiltered' => 1]],
            ['pages.health-records.risk-assessment', 'data-hr-ra-export', 'button', ['totalUnfiltered' => 1]],
            ['pages.health-records.death', 'data-hr-death-export', 'a', ['totalUnfiltered' => 1]],
        ];

        foreach ($cases as [$view, $marker, $tag, $data]) {
            $html = view($view, $data)->render();

            $this->assertStringContainsString($marker, $html, $view);
            $this->assertStringNotContainsString('data-export-empty="1"', $html, $view);
            if ($tag === 'button') {
                $this->assertDoesNotMatchRegularExpression('/<button[^>]*'.$marker.'[^>]*\sdisabled[\s>]/s', $html, $view);
            } else {
                $this->assertMatchesRegularExpression('/<a[^>]*\shref="[^"]+"[^>]*'.$marker.'/s', $html, $view);
            }
        }
    }
}
