<?php

namespace Tests\Feature;

use App\Mail\StaffAccountCredentialsMail;
use App\Models\User;
use App\Models\WorkerAppointment;
use App\Support\DemoStaffLogin;
use App\Support\StaffAccountStatus;
use App\Support\StaffRole;
use App\Support\StrongPassword;
use App\Support\UiRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class HealthWorkerCreateLoginFlowTest extends TestCase
{
    use RefreshDatabase;

    private function seedAdmin(): User
    {
        $admin = User::factory()->create([
            'first_name' => 'Maria',
            'middle_name' => 'Lopez',
            'last_name' => 'Santos',
            'email' => 'maria.admin.flow@example.test',
            'username' => 'maria.admin.flow',
            'password' => 'AdminFlow!1',
            'status' => StaffAccountStatus::ACTIVE,
            'must_change_password' => false,
        ]);

        $admin->assignCurrentAppointment([
            'role' => StaffRole::ADMIN,
            'assigned_barangay' => 'La Medalla',
            'assigned_zone' => 'Zone 1',
            'date_appointed' => '2020-01-01',
        ]);

        return $admin->fresh(['currentAppointment']);
    }

    private function mailedPassword(string $email): string
    {
        $password = null;
        Mail::assertSent(StaffAccountCredentialsMail::class, function (StaffAccountCredentialsMail $mail) use (&$password, $email): bool {
            if (! $mail->hasTo($email)) {
                return false;
            }
            $password = $mail->content()->with['temporaryPassword'];

            return true;
        });

        return (string) $password;
    }

    public function test_admin_create_worker_emails_a_generated_password_and_worker_must_replace_it(): void
    {
        Mail::fake();
        $admin = $this->seedAdmin();

        $this->post(route('login.store'), [
            'email' => 'maria.admin.flow@example.test',
            'password' => 'AdminFlow!1',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($admin);

        // No password (or confirmation) is typed by the admin any more.
        $this->post(route('user-management.health-workers.store'), [
            'first_name' => 'Created',
            'middle_name' => 'Flow',
            'last_name' => 'Worker',
            'email' => 'created.flow@example.test',
            'username' => 'created.flow',
            'mobile' => '09171234567',
            'role' => 'BHW',
            'status' => StaffAccountStatus::ACTIVE,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $worker = User::query()->where('email', 'created.flow@example.test')->firstOrFail();
        $this->assertSame('Created', $worker->first_name);
        $this->assertSame(StaffAccountStatus::ACTIVE, $worker->status);
        $this->assertSame($admin->id, $worker->created_by);
        $this->assertTrue($worker->must_change_password);
        $this->assertNotNull($worker->temp_password_issued_at);
        $this->assertNotNull($worker->temp_password_expires_at);
        $this->assertEqualsWithDelta(24 * 3600, $worker->temp_password_expires_at->getTimestamp() - $worker->temp_password_issued_at->getTimestamp(), 5);

        $appointment = WorkerAppointment::query()->where('user_id', $worker->id)->latest('appointment_id')->first();
        $this->assertNotNull($appointment);
        $this->assertSame(StaffRole::BHW, StaffRole::normalize($appointment->role));

        $temporary = $this->mailedPassword('created.flow@example.test');
        $this->assertTrue(StrongPassword::meetsRequirements($temporary));
        $this->assertNotSame($temporary, (string) $worker->password, 'stored hashed, not in clear text');
        $this->assertTrue(Hash::check($temporary, (string) $worker->password));

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertFalse(Auth::check());

        // First login creates the session, but every app route sends the worker to the change-password page.
        $this->post(route('login.store'), [
            'email' => 'created.flow@example.test',
            'password' => $temporary,
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($worker->fresh());
        $this->get(route('dashboard'))->assertRedirect(route('password.change.required'));
        $this->get(route('password.change.required'))->assertOk();

        // The new password must differ from the temporary one.
        $this->post(route('password.change.store'), [
            'new_password' => $temporary,
            'new_password_confirmation' => $temporary,
        ])->assertSessionHasErrors('new_password');
        $this->get(route('dashboard'))->assertRedirect(route('password.change.required'));

        $this->post(route('password.change.store'), [
            'new_password' => 'WorkerOwn!77',
            'new_password_confirmation' => 'WorkerOwn!77',
        ])->assertRedirect(route('profile.show'));

        $worker = $worker->fresh();
        $this->assertFalse($worker->must_change_password);
        $this->assertNull($worker->temp_password_issued_at);
        $this->assertNull($worker->temp_password_expires_at);

        $this->get(route('dashboard'))->assertOk()->assertSee('Created Flow Worker', false);
        $this->post(route('logout'))->assertRedirect(route('login'));

        // The temporary password is gone; the chosen one works and opens the dashboard.
        $this->post(route('login.store'), [
            'email' => 'created.flow@example.test',
            'password' => $temporary,
        ])->assertSessionHasErrors('email');
        $this->assertFalse(Auth::check());

        $this->post(route('login.store'), [
            'email' => 'created.flow@example.test',
            'password' => 'WorkerOwn!77',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($worker);
        $this->assertSame(StaffRole::BHW, session(UiRole::SESSION_KEY));
        $this->assertTrue(session(DemoStaffLogin::SESSION_LOGIN_ESTABLISHED));
        $this->get(route('dashboard'))->assertOk();

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login.store'), [
            'email' => 'maria.admin.flow@example.test',
            'password' => 'AdminFlow!1',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);
        $this->get(route('dashboard'))->assertOk()->assertSee('Maria Lopez Santos', false);
    }

    public function test_no_staff_email_verification_routes_remain(): void
    {
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $this->assertStringStartsNotWith('staff.email-verification.', (string) $route->getName());
        }

        $this->get('/staff/verify-email')->assertNotFound();
    }
}
