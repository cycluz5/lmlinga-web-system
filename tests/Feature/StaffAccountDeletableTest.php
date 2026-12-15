<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HealthWorkerAccountService;
use App\Support\DemoStaffLogin;
use App\Support\OpaqueId;
use App\Support\StaffAccountActivity;
use App\Support\StaffAccountStatus;
use App\Support\StaffRole;
use App\Support\UiRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class StaffAccountDeletableTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'This account has been used. Deactivate it instead.';

    protected function tearDown(): void
    {
        StaffAccountActivity::useReferenceResolver(null);

        parent::tearDown();
    }

    public function test_fresh_worker_with_pending_temporary_password_is_deletable_and_delete_works(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('del.fresh');
        $appointmentId = $worker->currentAppointment->getKey();

        $this->assertTrue(StaffAccountActivity::isDeletable($worker));

        $this->delete(route('user-management.health-workers.destroy', ['id' => (string) $worker->id]))
            ->assertRedirect(route('user-management.index', ['tab' => 'workers']))
            ->assertSessionHasNoErrors();

        $this->assertNotNull(User::queryWithDeleted()->find($worker->id)->deleted_at);
        $appointment = DB::table('worker_appointments')->where('id', $appointmentId)->first();
        $this->assertNotNull($appointment);
        $this->assertNotNull($appointment->end_of_appointment);
    }

    public function test_worker_who_completed_first_login_is_not_deletable_and_crafted_request_is_refused(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('del.used');
        $worker->forceFill([
            'temp_password_issued_at' => null,
            'temp_password_expires_at' => null,
            'must_change_password' => false,
        ])->save();

        $this->assertFalse(StaffAccountActivity::isDeletable($worker->fresh()));

        $this->delete(route('user-management.health-workers.destroy', ['id' => (string) $worker->id]))
            ->assertSessionHasErrors(['hw_status' => self::MESSAGE]);

        $worker = User::queryWithDeleted()->find($worker->id);
        $this->assertNull($worker->deleted_at);
        $this->assertNull($worker->currentAppointment?->end_of_appointment);
    }

    public function test_service_refuses_a_used_account_even_when_called_directly(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('del.service', temporary: false);

        try {
            app(HealthWorkerAccountService::class)->deleteAccount($worker);
            $this->fail('Expected the delete to be refused.');
        } catch (ValidationException $e) {
            $this->assertSame(self::MESSAGE, $e->errors()['hw_status'][0]);
        }

        $this->assertNull(User::queryWithDeleted()->find($worker->id)->deleted_at);
    }

    public function test_worker_referenced_by_another_table_is_not_deletable(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('del.referenced');
        $this->assertTrue(StaffAccountActivity::isDeletable($worker));

        // Discovered through the database's own foreign keys (not in the fallback list).
        Schema::create('zz_staff_activity_probe', function ($table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users');
        });
        DB::table('zz_staff_activity_probe')->insert(['owner_id' => $worker->id]);

        $this->assertFalse(StaffAccountActivity::isDeletable($worker->fresh()));

        $this->delete(route('user-management.health-workers.destroy', ['id' => (string) $worker->id]))
            ->assertSessionHasErrors(['hw_status' => self::MESSAGE]);
        $this->assertNull(User::queryWithDeleted()->find($worker->id)->deleted_at);

        DB::table('zz_staff_activity_probe')->delete();
        $this->assertTrue(StaffAccountActivity::isDeletable($worker->fresh()));
    }

    public function test_worker_referenced_through_the_fallback_list_is_not_deletable(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('del.fallback');

        DB::table('announcements')->insert([
            'title' => 'Used',
            'message' => 'Posted by the worker.',
            'event_date' => '2026-09-01',
            'target_group' => 'all',
            'posted_by_user_id' => $worker->id,
            'posted_by_role' => 'BHW',
            'posted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse(StaffAccountActivity::isDeletable($worker->fresh()));
    }

    public function test_automatic_role_only_appointment_and_audit_columns_do_not_count_as_activity(): void
    {
        $admin = $this->actingAsAdmin();
        $worker = $this->seedWorker('del.audit');
        $this->assertSame(1, DB::table('worker_appointments')->where('user_id', $worker->id)->count());

        // Deactivated and restored by an admin (deactivated_by audit column) is still "never used".
        $worker->deactivate(null, $admin->id);
        $this->assertNotNull(DB::table('users')->where('id', $worker->id)->value('deactivated_by'));

        $this->assertTrue(StaffAccountActivity::isDeletable($worker->fresh()));
    }

    public function test_introspection_failure_resolves_to_not_deletable(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('del.broken');
        $this->assertTrue(StaffAccountActivity::isDeletable($worker));

        StaffAccountActivity::useReferenceResolver(static function (): array {
            throw new RuntimeException('information_schema unavailable');
        });

        $this->assertFalse(StaffAccountActivity::isDeletable($worker->fresh()));
        $this->delete(route('user-management.health-workers.destroy', ['id' => (string) $worker->id]))
            ->assertSessionHasErrors(['hw_status' => self::MESSAGE]);
    }

    public function test_view_page_shows_delete_only_for_never_used_accounts(): void
    {
        $this->actingAsAdmin();
        $fresh = $this->seedWorker('del.ui.fresh');
        $used = $this->seedWorker('del.ui.used', temporary: false);

        $this->actingAsAdmin();
        $this->get(route('user-management.health-workers.view', ['id' => (string) $fresh->id]))
            ->assertOk()
            ->assertSee('data-hw-delete-id="'.OpaqueId::forUrl('w', (string) $fresh->id).'"', false)
            ->assertSee('Deactivating blocks sign-in and keeps all records.')
            ->assertDontSee('data-hw-delete-unavailable', false)
            ->assertDontSee('Delete is only available for accounts that were never used.');

        $this->actingAsAdmin();
        $this->get(route('user-management.health-workers.view', ['id' => (string) $used->id]))
            ->assertOk()
            ->assertDontSee('data-hw-delete-id', false)
            ->assertSee('data-hw-delete-unavailable', false)
            ->assertSee('Delete is only available for accounts that were never used. Deactivate this account to keep its history.')
            ->assertSee('Deactivate Account');
    }

    public function test_index_cards_offer_delete_only_for_never_used_accounts(): void
    {
        $this->actingAsAdmin();
        $fresh = $this->seedWorker('del.idx.fresh');
        $used = $this->seedWorker('del.idx.used', temporary: false);

        $this->actingAsAdmin();
        $index = $this->get(route('user-management.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-hw-delete-id="'.OpaqueId::forUrl('w', (string) $fresh->id).'"', $index);
        $this->assertStringNotContainsString('data-hw-delete-id="'.OpaqueId::forUrl('w', (string) $used->id).'"', $index);
        $this->assertStringContainsString('data-hw-deactivate-id="'.OpaqueId::forUrl('w', (string) $used->id).'"', $index);
    }

    private function actingAsAdmin(): User
    {
        $admin = User::query()->where('email', 'del.creator.admin@example.test')->first();
        if ($admin === null) {
            $admin = User::factory()->create([
                'email' => 'del.creator.admin@example.test',
                'username' => 'del.creator.admin',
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
        }

        $this->actingAs($admin);
        $this->withSession([
            UiRole::SESSION_KEY => StaffRole::ADMIN,
            DemoStaffLogin::SESSION_LOGIN_ESTABLISHED => true,
        ]);

        return $admin->fresh(['currentAppointment']);
    }

    /** A worker as the create-account flow leaves it: role-only appointment, temporary password pending. */
    private function seedWorker(string $handle, bool $temporary = true): User
    {
        $worker = User::factory()->create([
            'first_name' => 'Maria',
            'middle_name' => 'Cruz',
            'last_name' => 'Reyes',
            'email' => $handle.'@example.test',
            'username' => $handle,
            'password' => 'WorkerPass!123',
            'status' => StaffAccountStatus::ACTIVE,
            'must_change_password' => $temporary,
            'temp_password_issued_at' => $temporary ? now() : null,
            'temp_password_expires_at' => $temporary ? now()->addDays(3) : null,
        ]);
        $worker->assignCurrentAppointment([
            'role' => StaffRole::BHW,
            'assigned_barangay' => 'La Medalla',
            'date_appointed' => '2020-01-15',
        ]);

        return $worker->fresh(['currentAppointment']);
    }
}
