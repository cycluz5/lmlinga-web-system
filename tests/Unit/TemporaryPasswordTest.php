<?php

namespace Tests\Unit;

use App\Support\StrongPassword;
use App\Support\TemporaryPassword;
use Carbon\Carbon;
use Tests\TestCase;

class TemporaryPasswordTest extends TestCase
{
    public function test_generated_password_has_expected_length_and_character_classes(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $password = TemporaryPassword::generate();

            $this->assertSame(12, strlen($password));
            $this->assertMatchesRegularExpression('/[A-Z]/', $password);
            $this->assertMatchesRegularExpression('/[a-z]/', $password);
            $this->assertMatchesRegularExpression('/\d/', $password);
            $this->assertMatchesRegularExpression('/[^A-Za-z0-9]/', $password);
            $this->assertTrue(StrongPassword::meetsRequirements($password));
        }
    }

    public function test_generated_password_never_contains_ambiguous_characters(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->assertDoesNotMatchRegularExpression('/[0O1lI]/', TemporaryPassword::generate());
        }
    }

    public function test_generated_passwords_are_unique_over_many_generations(): void
    {
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            $seen[TemporaryPassword::generate()] = true;
        }

        $this->assertCount(200, $seen);
    }

    public function test_expires_at_defaults_to_24_hours_and_honours_config(): void
    {
        $from = Carbon::parse('2026-12-15 08:00:00');

        $this->assertSame('2026-12-16 08:00:00', TemporaryPassword::expiresAt($from)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-15 08:00:00', $from->format('Y-m-d H:i:s'), 'the start time is not mutated');

        config(['lmlinga.temporary_password.expiry_hours' => 48]);
        $this->assertSame('2026-12-17 08:00:00', TemporaryPassword::expiresAt($from)->format('Y-m-d H:i:s'));
        $this->assertSame(48, TemporaryPassword::expiryHours());

        config(['lmlinga.temporary_password.expiry_hours' => 2]);
        $this->assertEqualsWithDelta(2 * 3600, TemporaryPassword::expiresAt()->getTimestamp() - now()->getTimestamp(), 5);
    }
}
