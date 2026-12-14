<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DemoStaffLogin;
use App\Support\StaffAccountStatus;
use App\Support\StaffRole;
use App\Support\StrongPassword;
use App\Support\UserManagementErdMode;
use App\Support\UiRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StrongPasswordValidationTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateAdmin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin.password@example.test',
            'username' => 'admin.password',
            'password' => 'AdminPass!123',
            'status' => StaffAccountStatus::ACTIVE,
            'must_change_password' => false,
        ]);

        $admin->assignCurrentAppointment([
            'role' => StaffRole::ADMIN,
            'assigned_barangay' => 'La Medalla',
            'assigned_zone' => 'Zone 1',
            'date_appointed' => '2020-01-01',
        ]);

        $this->actingAs($admin);
        session([
            UiRole::SESSION_KEY => StaffRole::ADMIN,
            DemoStaffLogin::SESSION_LOGIN_ESTABLISHED => true,
        ]);

        return $admin;
    }

    /**
     * @return array<string, mixed>
     */
    private function validWorkerPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'New',
            'last_name' => 'Worker',
            'middle_name' => 'Q',
            'email' => 'new.worker@example.test',
            'username' => 'new.worker',
            'mobile' => '09170001111',
            'role' => 'BHW',
            'status' => StaffAccountStatus::ACTIVE,
        ], $overrides);
    }

    public function test_create_form_no_longer_validates_or_stores_a_typed_password(): void
    {
        $this->authenticateAdmin();

        // A weak typed password is not an error any more: the field is gone and the system generates the credential.
        $this->post(route('user-management.health-workers.store'), $this->validWorkerPayload([
            'password' => 'abcdefgh',
            'password_confirmation' => 'abcdefgh',
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $user = User::query()->where('email', 'new.worker@example.test')->firstOrFail();
        $this->assertFalse(Hash::check('abcdefgh', (string) $user->password));
    }

    public function test_generated_password_meets_the_strong_password_contract_and_is_hashed(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->authenticateAdmin();
        $this->post(route('user-management.health-workers.store'), $this->validWorkerPayload())
            ->assertRedirect();

        $user = User::query()->where('email', 'new.worker@example.test')->firstOrFail();
        $mailed = null;
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\StaffAccountCredentialsMail::class, function ($mail) use (&$mailed): bool {
            $mailed = $mail->content()->with['temporaryPassword'];

            return true;
        });

        $this->assertTrue(StrongPassword::meetsRequirements((string) $mailed));
        $this->assertTrue(Hash::check((string) $mailed, (string) $user->password));
        $this->assertNotSame($mailed, (string) $user->getAttributes()['password']);
    }

    public function test_strength_levels_match_contract(): void
    {
        $this->assertSame(StrongPassword::STRENGTH_WEAK, StrongPassword::strengthLevel('abc'));
        $this->assertSame(StrongPassword::STRENGTH_WEAK, StrongPassword::strengthLevel('12345678'));
        $this->assertSame(StrongPassword::STRENGTH_MEDIUM, StrongPassword::strengthLevel('Abcdefg1'));
        $this->assertSame(StrongPassword::STRENGTH_STRONG, StrongPassword::strengthLevel('StrongPass!1'));
    }

    public function test_change_password_page_shows_strong_password_hint(): void
    {
        $user = User::factory()->create([
            'email' => 'must.change@example.test',
            'username' => 'must.change',
            'password' => 'TempPass!1',
            'status' => StaffAccountStatus::ACTIVE,
            'must_change_password' => true,
        ]);
        $user->assignCurrentAppointment([
            'role' => StaffRole::BHW,
            'assigned_barangay' => 'La Medalla',
            'assigned_zone' => 'Zone 1',
            'date_appointed' => '2020-01-01',
        ]);
        $this->actingAs($user);

        $this->get(route('password.change.required'))
            ->assertOk()
            ->assertSee(StrongPassword::MESSAGE, false);
    }

    public function test_change_password_rejects_letters_only(): void
    {
        $user = User::factory()->create([
            'email' => 'must.change.weak@example.test',
            'username' => 'must.change.weak',
            'password' => 'TempPass!1',
            'status' => StaffAccountStatus::ACTIVE,
            'must_change_password' => true,
        ]);
        $user->assignCurrentAppointment([
            'role' => StaffRole::BHW,
            'assigned_barangay' => 'La Medalla',
            'assigned_zone' => 'Zone 1',
            'date_appointed' => '2020-01-01',
        ]);
        $this->actingAs($user);

        $this->post(route('password.change.store'), [
            'new_password' => 'abcdefgh',
            'new_password_confirmation' => 'abcdefgh',
        ])->assertSessionHasErrors('new_password');
    }

    public function test_contract_requires_capital_small_number_and_symbol(): void
    {
        $this->assertTrue(StrongPassword::meetsRequirements('Abcdef1!'));
        $this->assertFalse(StrongPassword::meetsRequirements('abcdef1!'), 'no capital letter');
        $this->assertFalse(StrongPassword::meetsRequirements('ABCDEF1!'), 'no small letter');
        $this->assertFalse(StrongPassword::meetsRequirements('Abcdefg!'), 'no number');
        $this->assertFalse(StrongPassword::meetsRequirements('Abcdefg1'), 'no symbol');
        $this->assertFalse(StrongPassword::meetsRequirements('Ab1!'), 'too short');
        $this->assertSame(
            'Use at least 8 characters with a capital letter, a small letter, a number, and a symbol.',
            StrongPassword::MESSAGE
        );
    }
}
