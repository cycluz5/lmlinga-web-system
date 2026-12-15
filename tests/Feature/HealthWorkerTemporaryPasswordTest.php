<?php

namespace Tests\Feature;

use App\Mail\StaffAccountCredentialsMail;
use App\Models\User;
use App\Support\LoginAttemptLockout;
use App\Support\StaffAccountStatus;
use App\Support\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AuthenticatesStaff;
use Tests\Support\LegacyResidentAccountsSchema;
use Tests\TestCase;

/**
 * System-generated, emailed, expiring temporary passwords for admin-created staff accounts.
 */
class HealthWorkerTemporaryPasswordTest extends TestCase
{
    use AuthenticatesStaff;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function createWorker(string $email = 'tmp.worker@example.test', string $role = StaffRole::BHW): User
    {
        $worker = User::factory()->create([
            'email' => $email,
            'username' => 'w.'.substr(md5($email), 0, 8),
            'password' => 'OldPass!123',
            'status' => StaffAccountStatus::ACTIVE,
            'must_change_password' => false,
        ]);
        $worker->assignCurrentAppointment([
            'role' => $role,
            'assigned_barangay' => 'La Medalla',
            'assigned_zone' => 'Zone 1',
            'date_appointed' => '2020-01-01',
        ]);

        return $worker->fresh(['currentAppointment']);
    }

    private function lastMailedPassword(): string
    {
        $password = null;
        Mail::assertSent(StaffAccountCredentialsMail::class, function (StaffAccountCredentialsMail $mail) use (&$password): bool {
            $password = $mail->content()->with['temporaryPassword'];

            return true;
        });

        return (string) $password;
    }

    private function storeRoute(): string
    {
        return route('user-management.health-workers.store');
    }

    public function test_create_rejects_nothing_about_password_and_emails_one_generated_password(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.tp@example.test', 'username' => 'adm.tp']);

        $this->post($this->storeRoute(), [
            'first_name' => 'Pat',
            'last_name' => 'Worker',
            'email' => 'pat.tp@gmail.com',
            'username' => 'pat.tp',
            'mobile' => '09171234567',
            'role' => 'BHW',
            'status' => StaffAccountStatus::ACTIVE,
            // A typed password is ignored: the system generates the credential.
            'password' => 'TypedByAdmin!1',
            'password_confirmation' => 'TypedByAdmin!1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $worker = User::query()->where('email', 'pat.tp@gmail.com')->firstOrFail();
        Mail::assertSent(StaffAccountCredentialsMail::class, 1);
        $mailed = $this->lastMailedPassword();

        $this->assertNotSame('TypedByAdmin!1', $mailed);
        $this->assertFalse(Hash::check('TypedByAdmin!1', (string) $worker->password));
        $this->assertTrue(Hash::check($mailed, (string) $worker->password));
    }

    public function test_create_form_has_no_password_fields_and_shows_the_expiry_note(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.form@example.test', 'username' => 'adm.form']);

        $html = $this->get(route('user-management.health-workers.create'))->assertOk()->getContent();

        $this->assertStringNotContainsString('name="password"', $html);
        $this->assertStringNotContainsString('password_confirmation', $html);
        $this->assertStringNotContainsString('data-hw-create-generate', $html);
        $this->assertStringContainsString('A temporary password will be generated and emailed to the worker. It expires in 24 hours.', $html);
    }

    public function test_create_form_has_no_account_status_field(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.nostatus@example.test', 'username' => 'adm.nostatus']);

        $html = $this->get(route('user-management.health-workers.create'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Account Status', $html);
        $this->assertStringNotContainsString('name="status"', $html);
    }

    public function test_new_account_is_always_created_active_even_if_a_status_is_posted(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.active@example.test', 'username' => 'adm.active']);

        // No status posted at all: the create request must still succeed.
        $this->post($this->storeRoute(), [
            'first_name' => 'Nora',
            'last_name' => 'Default',
            'email' => 'nora.default@gmail.com',
            'username' => 'nora.default',
            'mobile' => '09172846391',
            'role' => 'BHW',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // A crafted request cannot create an inactive account.
        $this->post($this->storeRoute(), [
            'first_name' => 'Ivan',
            'last_name' => 'Crafted',
            'email' => 'ivan.crafted@gmail.com',
            'username' => 'ivan.crafted',
            'mobile' => '09183759204',
            'role' => 'BHW',
            'status' => 'Inactive',
        ])->assertRedirect()->assertSessionHasNoErrors();

        foreach (['nora.default@gmail.com', 'ivan.crafted@gmail.com'] as $email) {
            $worker = User::query()->where('email', $email)->firstOrFail();
            $this->assertTrue($worker->isActive(), $email.' must start Active');
        }
    }

    public function test_credentials_mail_states_expiry_and_has_no_code_text(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.mail@example.test', 'username' => 'adm.mail']);
        $this->post($this->storeRoute(), [
            'first_name' => 'Mail', 'last_name' => 'Check', 'email' => 'mail.check@gmail.com',
            'username' => 'mail.check', 'mobile' => '09171234567', 'role' => 'BHW', 'status' => StaffAccountStatus::ACTIVE,
        ])->assertRedirect();

        Mail::assertSent(StaffAccountCredentialsMail::class, function (StaffAccountCredentialsMail $mail): bool {
            $html = $mail->render();

            return str_contains($html, 'valid for 24 hours')
                && str_contains($html, 'set a new password')
                && ! str_contains($html, '6-digit')
                && ! str_contains($html, 'code');
        });
    }

    public function test_expired_temporary_password_cannot_log_in_and_counts_like_a_wrong_password(): void
    {
        $admin = $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.exp@example.test', 'username' => 'adm.exp']);
        $worker = $this->createWorker('exp.worker@example.test');
        $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]))->assertRedirect();
        $temporary = $this->lastMailedPassword();
        $this->post(route('logout'));
        Auth::forgetGuards();

        $this->travel(25)->hours();

        $this->post(route('login.store'), ['email' => $worker->email, 'password' => $temporary])
            ->assertSessionHasErrors(['email' => LoginAttemptLockout::GENERIC_FAILURE]);
        $this->assertFalse(Auth::check());

        // Four more failures lock the account exactly like wrong passwords do.
        for ($i = 0; $i < 4; $i++) {
            $this->post(route('login.store'), ['email' => $worker->email, 'password' => $temporary]);
        }
        $this->assertTrue(LoginAttemptLockout::isLocked(LoginAttemptLockout::NAMESPACE_WORKER, $worker->email));
        $this->assertNotNull($admin);
    }

    public function test_temporary_password_is_valid_before_it_expires(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.ok@example.test', 'username' => 'adm.ok']);
        $worker = $this->createWorker('ok.worker@example.test');
        $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]))->assertRedirect();
        $temporary = $this->lastMailedPassword();
        $this->post(route('logout'));
        Auth::forgetGuards();

        $this->travel(23)->hours();

        $this->post(route('login.store'), ['email' => $worker->email, 'password' => $temporary])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($worker->fresh());
    }

    public function test_send_new_temporary_password_replaces_the_old_password_and_lifts_lockout(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.reset@example.test', 'username' => 'adm.reset']);
        $worker = $this->createWorker('reset.worker@example.test');
        for ($i = 0; $i < 5; $i++) {
            LoginAttemptLockout::recordFailure(LoginAttemptLockout::NAMESPACE_WORKER, $worker->email);
        }
        $this->assertTrue(LoginAttemptLockout::isLocked(LoginAttemptLockout::NAMESPACE_WORKER, $worker->email));

        Log::spy();
        $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]))
            ->assertRedirect(route('user-management.health-workers.view', ['id' => $worker->id]))
            ->assertSessionHas('mail_warning', false);

        $mailed = $this->lastMailedPassword();
        Mail::assertSent(StaffAccountCredentialsMail::class, fn (StaffAccountCredentialsMail $m) => $m->hasTo('reset.worker@example.test'));

        $fresh = $worker->fresh();
        $this->assertFalse(Hash::check('OldPass!123', (string) $fresh->password));
        $this->assertTrue(Hash::check($mailed, (string) $fresh->password));
        $this->assertTrue($fresh->must_change_password);
        $this->assertNotNull($fresh->temp_password_issued_at);
        $this->assertNotNull($fresh->temp_password_expires_at);
        $this->assertFalse(LoginAttemptLockout::isLocked(LoginAttemptLockout::NAMESPACE_WORKER, $worker->email));

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) use ($mailed, $worker): bool {
            return $message === 'staff.temp_password.issued'
                && $context['reason'] === 'reset'
                && (int) $context['target_id'] === (int) $worker->id
                && ! str_contains(json_encode($context), $mailed);
        })->once();
    }

    public function test_old_password_stops_working_after_a_new_temporary_password_is_sent(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.old@example.test', 'username' => 'adm.old']);
        $worker = $this->createWorker('old.worker@example.test');
        $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]))->assertRedirect();
        $this->post(route('logout'));
        Auth::forgetGuards();

        $this->post(route('login.store'), ['email' => $worker->email, 'password' => 'OldPass!123'])
            ->assertSessionHasErrors('email');
        $this->assertFalse(Auth::check());
    }

    public function test_temporary_password_action_is_admin_only(): void
    {
        $worker = $this->createWorker('target.worker@example.test');
        $this->actingAsStaff(StaffRole::BHW, ['email' => 'bhw.tp@example.test', 'username' => 'bhw.tp']);

        $response = $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]));
        $this->assertContains($response->getStatusCode(), [302, 403, 404]);
        if ($response->getStatusCode() === 302) {
            $this->assertNotSame(route('user-management.health-workers.view', ['id' => $worker->id]), $response->headers->get('Location'));
        }
        Mail::assertNothingSent();
        $this->assertTrue(Hash::check('OldPass!123', (string) $worker->fresh()->password));
    }

    public function test_temporary_password_action_is_throttled(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.thr@example.test', 'username' => 'adm.thr']);
        $worker = $this->createWorker('thr.worker@example.test');

        for ($i = 0; $i < 6; $i++) {
            $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]))->assertRedirect();
        }
        $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]))->assertStatus(429);
    }

    public function test_admin_cannot_issue_a_temporary_password_to_themselves(): void
    {
        $admin = $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.self@example.test', 'username' => 'adm.self', 'password' => 'AdminSelf!1']);
        $this->createWorker('other.admin@example.test', StaffRole::ADMIN);

        $this->post(route('user-management.health-workers.temp-password', ['id' => $admin->id]))
            ->assertSessionHasErrors('hw_password');

        Mail::assertNothingSent();
        $this->assertTrue(Hash::check('AdminSelf!1', (string) $admin->fresh()->password));
    }

    public function test_inactive_account_gets_no_temporary_password(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.inact@example.test', 'username' => 'adm.inact']);
        $worker = $this->createWorker('inactive.worker@example.test');
        $worker->forceFill(['status' => StaffAccountStatus::INACTIVE])->save();

        $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]))
            ->assertSessionHasErrors('hw_password');

        Mail::assertNothingSent();
        $this->assertTrue(Hash::check('OldPass!123', (string) $worker->fresh()->password));
    }

    public function test_view_and_edit_pages_show_status_and_the_send_button_without_password_inputs(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.ui@example.test', 'username' => 'adm.ui']);
        $worker = $this->createWorker('ui.worker@example.test');

        $view = $this->get(route('user-management.health-workers.view', ['id' => $worker->id]))->assertOk();
        $view->assertSee('No temporary password pending.');
        $view->assertSee('Send new temporary password');

        $edit = $this->get(route('user-management.health-workers.edit', ['id' => $worker->id]))->assertOk();
        $edit->assertSee('Send new temporary password');
        $this->assertStringNotContainsString('name="hw_password"', $edit->getContent());

        $this->post(route('user-management.health-workers.temp-password', ['id' => $worker->id]))->assertRedirect();
        $this->get(route('user-management.health-workers.view', ['id' => $worker->id]))
            ->assertOk()
            ->assertSee('Temporary password pending until');

        $this->get(route('user-management.index', ['tab' => 'workers']))
            ->assertOk()
            ->assertSee('data-hw-temp-password-state="pending"', false);

        $this->travel(25)->hours();
        $this->get(route('user-management.health-workers.view', ['id' => $worker->id]))
            ->assertOk()
            ->assertSee('Temporary password expired');
    }

    public function test_update_no_longer_accepts_a_password(): void
    {
        $this->actingAsStaff(StaffRole::ADMIN, ['email' => 'adm.upd@example.test', 'username' => 'adm.upd']);
        $worker = $this->createWorker('upd.worker@example.test');

        $payload = [
            'hw_first_name' => 'Upd', 'hw_last_name' => 'Worker', 'hw_email' => 'upd.worker@example.test',
            'hw_mobile' => '09171234567', 'hw_role' => 'BHW', 'hw_status' => StaffAccountStatus::ACTIVE,
            'hw_username' => 'upd.worker', 'hw_assigned_barangay' => 'La Medalla', 'hw_assigned_zone' => ['Zone 1'],
            'hw_date_appointed' => '2020-01-01', 'hw_dob' => '1990-01-01', 'sex' => 'Female', 'hw_civil_status' => 'Single',
            'hw_nationality' => 'Filipino', 'hw_house_no' => '1', 'hw_street' => 'Main', 'hw_purok_zone' => 'Zone 1',
            'hw_barangay' => 'La Medalla', 'hw_municipality' => 'Daraga', 'hw_province' => 'Albay', 'hw_zip' => '4501',
            'hw_password' => 'ShouldBeIgnored!1', 'hw_password_confirmation' => 'ShouldBeIgnored!1',
        ];

        $this->put(route('user-management.health-workers.update', ['id' => $worker->id]), $payload);

        Mail::assertNothingSent();
        $this->assertFalse(Hash::check('ShouldBeIgnored!1', (string) $worker->fresh()->password));
        $this->assertTrue(Hash::check('OldPass!123', (string) $worker->fresh()->password));
    }

    public function test_service_refuses_a_temporary_password_for_the_last_active_admin(): void
    {
        $lastAdmin = $this->createWorker('last.admin@example.test', StaffRole::ADMIN);
        $actor = $this->createWorker('actor.bhw@example.test', StaffRole::BHW);
        // Migrations seed a default administrator; make this one the only active admin.
        User::query()->whereNotIn((new User)->getKeyName(), [$lastAdmin->getKey(), $actor->getKey()])
            ->update(['status' => StaffAccountStatus::INACTIVE]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        try {
            app(\App\Services\HealthWorkerAccountService::class)->issueTemporaryPassword($lastAdmin, $actor);
        } finally {
            Mail::assertNothingSent();
            $this->assertTrue(Hash::check('OldPass!123', (string) $lastAdmin->fresh()->password));
        }
    }

    public function test_migration_is_idempotent_and_clears_pending_staff_verification(): void
    {
        // PHPUnit does not build resident_accounts from migrations; create the legacy shape first.
        LegacyResidentAccountsSchema::ensure();
        $this->assertTrue(Schema::hasTable('resident_accounts'));
        $this->assertTrue(Schema::hasColumn('users', 'temp_password_expires_at'));

        $worker = $this->createWorker('mig.worker@example.test');
        DB::table('staff_email_verifications')->insert([
            'user_id' => $worker->id,
            'email' => $worker->email,
            'attempts' => 0,
            'sends_in_window' => 0,
            'verified_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require base_path('database/migrations/2026_12_15_100000_add_temp_password_expiry_and_clear_pending_staff_verification.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumn('resident_accounts', 'temp_password_expires_at'));
        $this->assertTrue(Schema::hasColumn('resident_accounts', 'temp_password_issued_at'));
        $this->assertTrue(Schema::hasColumn('resident_accounts', 'must_change_password'));

        $this->assertNotNull(DB::table('staff_email_verifications')->where('user_id', $worker->id)->value('verified_at'));
        $this->assertTrue(Schema::hasColumn('users', 'temp_password_expires_at'));

        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('users', 'temp_password_expires_at'));
        $this->assertFalse(Schema::hasColumn('resident_accounts', 'temp_password_expires_at'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('users', 'temp_password_expires_at'));
    }
}
