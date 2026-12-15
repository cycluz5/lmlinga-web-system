<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HealthWorkerAccountService;
use App\Support\AccountDisableReason;
use App\Support\DemoStaffLogin;
use App\Support\LoginAttemptLockout;
use App\Support\OpaqueId;
use App\Support\StaffAccountStatus;
use App\Support\StaffRole;
use App\Support\UiRole;
use App\Support\UserManagementErdMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClientTestingErdSchema;
use Tests\TestCase;

class DeceasedStaffAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_deactivating_as_deceased_sets_inactive_and_bookkeeping_columns(): void
    {
        $admin = $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.one');
        $appointmentsBefore = $worker->appointments()->count();

        $this->post(route('user-management.health-workers.deactivate', ['id' => (string) $worker->id]), [
            'reason' => AccountDisableReason::DECEASED,
        ])->assertRedirect(route('user-management.index', ['tab' => 'workers']))
            ->assertSessionHas('status');

        $worker->refresh();
        $this->assertSame(StaffAccountStatus::INACTIVE, StaffAccountStatus::normalize($worker->status));
        $this->assertSame(AccountDisableReason::DECEASED, $worker->deactivated_reason);
        $this->assertNotNull($worker->deactivated_at);
        $this->assertSame((int) $admin->id, (int) $worker->deactivated_by);
        $this->assertSame($appointmentsBefore, $worker->appointments()->count());
        $this->assertTrue($worker->isDeactivatedAsDeceased());
    }

    public function test_reason_is_required_for_the_deactivate_request(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.noreason');

        $this->post(route('user-management.health-workers.deactivate', ['id' => (string) $worker->id]))
            ->assertSessionHasErrors(['reason' => 'Choose a reason.']);

        $worker->refresh();
        $this->assertTrue($worker->isActive());
        $this->assertNull($worker->deactivated_reason);
    }

    public function test_each_reason_is_stored_and_other_is_not_deceased(): void
    {
        $this->actingAsAdmin();

        foreach ([
            AccountDisableReason::ADMIN,
            AccountDisableReason::ENDED_SERVICE,
            AccountDisableReason::DECEASED,
        ] as $reason) {
            $worker = $this->seedWorker('dec.reason.'.$reason);

            $this->post(route('user-management.health-workers.deactivate', ['id' => (string) $worker->id]), [
                'reason' => $reason,
            ])->assertRedirect(route('user-management.index', ['tab' => 'workers']));

            $worker->refresh();
            $this->assertFalse($worker->isActive());
            $this->assertSame($reason, $worker->deactivated_reason);
            $this->assertNotNull($worker->deactivated_at);
            $this->assertSame($reason === AccountDisableReason::DECEASED, $worker->isDeactivatedAsDeceased());
        }
    }

    public function test_service_defaults_to_other_when_called_without_a_reason(): void
    {
        $worker = $this->seedWorker('dec.svc.default');

        app(HealthWorkerAccountService::class)->deactivateAccount($worker);

        $this->assertSame(AccountDisableReason::ADMIN, $worker->fresh()->deactivated_reason);
    }

    public function test_invalid_reason_is_rejected(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.badreason');

        $this->post(route('user-management.health-workers.deactivate', ['id' => (string) $worker->id]), [
            'reason' => 'something-else',
        ])->assertSessionHasErrors('reason');

        $this->assertTrue($worker->fresh()->isActive());
    }

    public function test_admin_target_is_refused_for_both_reasons(): void
    {
        $this->actingAsAdmin();
        $target = $this->seedWorker('dec.admin.target', StaffRole::ADMIN);

        foreach ([AccountDisableReason::DECEASED, AccountDisableReason::ADMIN, AccountDisableReason::ENDED_SERVICE] as $reason) {
            $this->post(route('user-management.health-workers.deactivate', ['id' => (string) $target->id]), [
                'reason' => $reason,
            ])->assertSessionHasErrors('hw_status');
        }

        $target->refresh();
        $this->assertTrue($target->isActive());
        $this->assertNull($target->deactivated_reason);
    }

    public function test_self_is_refused_and_last_active_admin_stays_active(): void
    {
        $admin = $this->actingAsAdmin();

        $this->post(route('user-management.health-workers.deactivate', ['id' => (string) $admin->id]), [
            'reason' => AccountDisableReason::DECEASED,
        ])->assertSessionHasErrors('hw_status');

        $admin->refresh();
        $this->assertTrue($admin->isActive());
        $this->assertNull($admin->deactivated_reason);

        $this->expectException(ValidationException::class);
        app(HealthWorkerAccountService::class)->deactivateAccount($admin, AccountDisableReason::DECEASED, (int) $admin->id);
    }

    public function test_service_rejects_unknown_reason(): void
    {
        $worker = $this->seedWorker('dec.svc.reason');

        $this->expectException(ValidationException::class);
        app(HealthWorkerAccountService::class)->deactivateAccount($worker, 'bogus');
    }

    public function test_login_fails_generically_after_marked_deceased_and_session_is_cut(): void
    {
        $admin = $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.login');

        // The worker has a live session in their own browser.
        $this->actingAs($worker);
        $this->withSession([
            Auth::guard()->getName() => $worker->getAuthIdentifier(),
            UiRole::SESSION_KEY => StaffRole::BHW,
            DemoStaffLogin::SESSION_LOGIN_ESTABLISHED => true,
        ]);
        $this->get(route('dashboard'))->assertOk();

        app(HealthWorkerAccountService::class)->deactivateAccount($worker, AccountDisableReason::DECEASED, (int) $admin->id);

        $this->actingAs($worker->fresh());
        $this->withSession([
            Auth::guard()->getName() => $worker->getAuthIdentifier(),
            UiRole::SESSION_KEY => StaffRole::BHW,
            DemoStaffLogin::SESSION_LOGIN_ESTABLISHED => true,
        ]);
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->flushSession();
        $response = $this->post(route('login.store'), [
            'email' => 'dec.login@example.test',
            'password' => 'WorkerPass!123',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $message = session('errors')->first('email');
        $this->assertSame(LoginAttemptLockout::GENERIC_FAILURE, $message);
        $this->assertStringNotContainsStringIgnoringCase('deceased', $message);
        $this->assertStringNotContainsStringIgnoringCase('death', $message);
    }

    public function test_activate_clears_columns_and_login_works_again(): void
    {
        $admin = $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.restore');
        app(HealthWorkerAccountService::class)->deactivateAccount($worker, AccountDisableReason::DECEASED, (int) $admin->id);

        $this->actingAsAdmin();
        $this->post(route('user-management.health-workers.activate', ['id' => (string) $worker->id]))
            ->assertRedirect(route('user-management.index', ['tab' => 'workers']));

        $worker->refresh();
        $this->assertTrue($worker->isActive());
        $this->assertNull($worker->deactivated_at);
        $this->assertNull($worker->deactivated_reason);
        $this->assertNull($worker->deactivated_by);

        $this->app['auth']->logout();
        $this->flushSession();
        $this->post(route('login.store'), [
            'email' => 'dec.restore@example.test',
            'password' => 'WorkerPass!123',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    public function test_inactive_account_can_be_upgraded_to_deceased_and_never_downgraded(): void
    {
        $admin = $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.upgrade');
        $service = app(HealthWorkerAccountService::class);

        $service->deactivateAccount($worker, null, (int) $admin->id);
        $this->assertSame(AccountDisableReason::ADMIN, $worker->fresh()->deactivated_reason);

        $service->deactivateAccount($worker, AccountDisableReason::DECEASED, (int) $admin->id);
        $this->assertSame(AccountDisableReason::DECEASED, $worker->fresh()->deactivated_reason);
        $this->assertFalse($worker->fresh()->isActive());

        $service->deactivateAccount($worker, AccountDisableReason::ADMIN, (int) $admin->id);
        $this->assertSame(AccountDisableReason::DECEASED, $worker->fresh()->deactivated_reason);
        $service->deactivateAccount($worker, AccountDisableReason::ENDED_SERVICE, (int) $admin->id);
        $this->assertSame(AccountDisableReason::DECEASED, $worker->fresh()->deactivated_reason);
    }

    public function test_inactive_account_reason_can_be_changed_between_other_and_ended_service(): void
    {
        $admin = $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.change');
        $service = app(HealthWorkerAccountService::class);

        $service->deactivateAccount($worker, AccountDisableReason::ADMIN, (int) $admin->id);
        $service->deactivateAccount($worker, AccountDisableReason::ENDED_SERVICE, (int) $admin->id);
        $this->assertSame(AccountDisableReason::ENDED_SERVICE, $worker->fresh()->deactivated_reason);
        $this->assertFalse($worker->fresh()->isActive());
    }

    public function test_edit_form_cannot_flip_a_deceased_account_to_active(): void
    {
        $admin = $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.edit');
        app(HealthWorkerAccountService::class)->deactivateAccount($worker, AccountDisableReason::DECEASED, (int) $admin->id);

        $this->actingAsAdmin();
        $this->from(route('user-management.health-workers.edit', ['id' => (string) $worker->id]))
            ->put(
                route('user-management.health-workers.update', ['id' => (string) $worker->id]),
                $this->updatePayload($worker->fresh(['currentAppointment']), ['hw_status' => StaffAccountStatus::ACTIVE])
            )
            ->assertSessionHasErrors('hw_status');

        $worker->refresh();
        $this->assertFalse($worker->isActive());
        $this->assertSame(AccountDisableReason::DECEASED, $worker->deactivated_reason);
    }

    public function test_edit_form_status_change_keeps_bookkeeping_consistent(): void
    {
        $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.edit.plain');

        $this->put(
            route('user-management.health-workers.update', ['id' => (string) $worker->id]),
            $this->updatePayload($worker, ['hw_status' => StaffAccountStatus::INACTIVE])
        )->assertSessionHasNoErrors();
        $worker->refresh();
        $this->assertFalse($worker->isActive());
        $this->assertSame(AccountDisableReason::ADMIN, $worker->deactivated_reason);

        $this->put(
            route('user-management.health-workers.update', ['id' => (string) $worker->id]),
            $this->updatePayload($worker->fresh(['currentAppointment']), ['hw_status' => StaffAccountStatus::ACTIVE])
        )->assertSessionHasNoErrors();
        $worker->refresh();
        $this->assertTrue($worker->isActive());
        $this->assertNull($worker->deactivated_reason);
    }

    public function test_non_admin_cannot_call_the_endpoint(): void
    {
        $worker = $this->seedWorker('dec.nonadmin.target');
        $actor = $this->seedWorker('dec.nonadmin.actor');
        $this->actingAs($actor);
        $this->withSession([
            UiRole::SESSION_KEY => StaffRole::BHW,
            DemoStaffLogin::SESSION_LOGIN_ESTABLISHED => true,
        ]);

        $this->post(route('user-management.health-workers.deactivate', ['id' => (string) $worker->id]), [
            'reason' => AccountDisableReason::DECEASED,
        ])->assertForbidden();

        $this->assertTrue($worker->fresh()->isActive());
    }

    public function test_single_deactivate_button_modal_reasons_and_chips_render(): void
    {
        $admin = $this->actingAsAdmin();
        $worker = $this->seedWorker('dec.ui.worker');
        $peerAdmin = $this->seedWorker('dec.ui.peer', StaffRole::ADMIN);
        $gone = $this->seedWorker('dec.ui.gone');
        $resigned = $this->seedWorker('dec.ui.resigned');
        $other = $this->seedWorker('dec.ui.other');
        $service = app(HealthWorkerAccountService::class);
        $service->deactivateAccount($gone, AccountDisableReason::DECEASED, (int) $admin->id);
        $service->deactivateAccount($resigned, AccountDisableReason::ENDED_SERVICE, (int) $admin->id);
        $service->deactivateAccount($other, AccountDisableReason::ADMIN, (int) $admin->id);

        $this->actingAsAdmin();
        $index = $this->get(route('user-management.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Mark as deceased', $index);
        $this->assertStringNotContainsString('data-hw-deactivate-reason=', $index);
        $this->assertStringNotContainsString('mark-deceased', $index);
        $this->assertStringContainsString('data-hw-deactivate-id="'.$this->opaque($worker->id).'"', $index);
        $this->assertStringNotContainsString('data-hw-deactivate-id="'.$this->opaque($admin->id).'"', $index);
        $this->assertStringNotContainsString('data-hw-deactivate-id="'.$this->opaque($peerAdmin->id).'"', $index);
        $this->assertStringNotContainsString('data-hw-deactivate-id="'.$this->opaque($gone->id).'"', $index);
        $this->assertStringContainsString('Inactive — Deceased', $index);
        $this->assertStringContainsString('lml-hw-card__status--deceased', $index);
        $this->assertStringContainsString('Inactive — Ended service', $index);
        $this->assertStringContainsString('lml-hw-card__status--ended', $index);
        $this->assertStringContainsString('data-hw-deactivate-reasons', $index);
        $this->assertStringContainsString('Ended service / resigned', $index);
        $this->assertStringContainsString('Account owner is deceased', $index);
        $this->assertStringContainsString('value="ended_service" required', $index);
        $this->assertStringContainsString('value="admin" required', $index);
        $this->assertStringNotContainsString('value="admin" checked', $index);
        $this->assertStringNotContainsString('value="deceased" checked', $index);
        $this->assertStringNotContainsString('value="ended_service" checked', $index);

        $this->actingAsAdmin();
        $this->get(route('user-management.health-workers.view', ['id' => (string) $worker->id]))
            ->assertOk()
            ->assertSee('Deactivate Account')
            ->assertDontSee('Mark as deceased')
            ->assertDontSee('data-hw-deactivate-reason=', false)
            ->assertDontSee('Change reason');

        $this->actingAsAdmin();
        $this->get(route('user-management.health-workers.view', ['id' => (string) $peerAdmin->id]))
            ->assertOk()
            ->assertDontSee('Mark as deceased')
            ->assertDontSee('data-hw-deactivate-id', false);

        $this->actingAsAdmin();
        $this->get(route('user-management.health-workers.view', ['id' => (string) $gone->id]))
            ->assertOk()
            ->assertSee('Inactive — Deceased')
            ->assertSee('lml-hw-view__status--deceased', false)
            ->assertSee('Deactivated on')
            ->assertSee('(Deceased)')
            ->assertDontSee('Mark as deceased')
            ->assertDontSee('Change reason')
            ->assertSee('Activate Account');

        $this->actingAsAdmin();
        $this->get(route('user-management.health-workers.view', ['id' => (string) $resigned->id]))
            ->assertOk()
            ->assertSee('Inactive — Ended service')
            ->assertSee('lml-hw-view__status--ended', false)
            ->assertSee('(Ended service)')
            ->assertSee('Change reason')
            ->assertSee('data-hw-deactivate-change="1"', false)
            ->assertSee('Activate Account');

        $this->actingAsAdmin();
        $this->get(route('user-management.health-workers.view', ['id' => (string) $other->id]))
            ->assertOk()
            ->assertSee('lml-hw-view__status--inactive', false)
            ->assertSee('(Other)')
            ->assertDontSee('Inactive — Other')
            ->assertSee('Change reason');
    }

    public function test_edit_page_locks_status_for_deceased_accounts(): void
    {
        $admin = $this->actingAsAdmin();
        $gone = $this->seedWorker('dec.ui.edit');
        app(HealthWorkerAccountService::class)->deactivateAccount($gone, AccountDisableReason::DECEASED, (int) $admin->id);

        $this->actingAsAdmin();
        $this->get(route('user-management.health-workers.edit', ['id' => (string) $gone->id]))
            ->assertOk()
            ->assertSee('data-hw-status-locked', false)
            ->assertSee('Use Activate on the view page to restore');
    }

    public function test_erd_mode_marks_user_management_row_deceased_and_activate_clears_it(): void
    {
        ClientTestingErdSchema::ensure();
        UserManagementErdMode::resetCachedState();
        $this->assertSame('user_management', UserManagementErdMode::staffTableName());

        $admin = $this->createErdStaff('erd.dec.admin@example.test', 'erd.dec.admin', StaffRole::ADMIN);
        $worker = $this->createErdStaff('erd.dec.bhw@example.test', 'erd.dec.bhw', StaffRole::BHW);

        $this->actingAs($admin);
        $this->withSession([
            UiRole::SESSION_KEY => StaffRole::ADMIN,
            DemoStaffLogin::SESSION_LOGIN_ESTABLISHED => true,
        ]);

        $this->post(route('user-management.health-workers.deactivate', ['id' => (string) $worker->getKey()]), [
            'reason' => AccountDisableReason::DECEASED,
        ])->assertRedirect(route('user-management.index', ['tab' => 'workers']));

        $row = DB::table('user_management')->where('user_id', $worker->getKey())->first();
        $this->assertSame(StaffAccountStatus::INACTIVE, StaffAccountStatus::normalize($row->status));
        $this->assertSame(AccountDisableReason::DECEASED, $row->deactivated_reason);
        $this->assertNotNull($row->deactivated_at);
        $this->assertSame((int) $admin->getKey(), (int) $row->deactivated_by);

        $this->post(route('user-management.health-workers.activate', ['id' => (string) $worker->getKey()]))
            ->assertRedirect(route('user-management.index', ['tab' => 'workers']));

        $row = DB::table('user_management')->where('user_id', $worker->getKey())->first();
        $this->assertSame(StaffAccountStatus::ACTIVE, StaffAccountStatus::normalize($row->status));
        $this->assertNull($row->deactivated_reason);
        $this->assertNull($row->deactivated_at);
        $this->assertNull($row->deactivated_by);
    }

    private function opaque(int|string $id): string
    {
        return OpaqueId::forUrl('w', (string) $id);
    }

    private function actingAsAdmin(): User
    {
        $admin = User::query()->where('email', 'dec.creator.admin@example.test')->first();
        if ($admin === null) {
            $admin = User::factory()->create([
                'email' => 'dec.creator.admin@example.test',
                'username' => 'dec.creator.admin',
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

    private function seedWorker(string $handle, string $role = StaffRole::BHW): User
    {
        $worker = User::factory()->create([
            'first_name' => 'Maria',
            'middle_name' => 'Cruz',
            'last_name' => 'Reyes',
            'email' => $handle.'@example.test',
            'username' => $handle,
            'password' => 'WorkerPass!123',
            'status' => StaffAccountStatus::ACTIVE,
            'must_change_password' => false,
        ]);
        $worker->assignCurrentAppointment([
            'role' => $role,
            'assigned_barangay' => 'La Medalla',
            'assigned_zone' => 'Zone 1',
            'date_appointed' => '2020-01-15',
            'end_of_appointment' => '2030-12-31',
        ]);

        return $worker->fresh(['currentAppointment']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function updatePayload(User $worker, array $overrides = []): array
    {
        $appointment = $worker->currentAppointment;

        return array_merge([
            'sex' => (string) $worker->sex,
            'hw_first_name' => (string) $worker->first_name,
            'hw_last_name' => (string) $worker->last_name,
            'hw_middle_name' => (string) ($worker->middle_name ?: 'Cruz'),
            'hw_suffix' => (string) ($worker->suffix ?? 'N/A'),
            'hw_dob' => $worker->date_of_birth?->format('Y-m-d') ?? '1990-02-02',
            'hw_civil_status' => (string) ($worker->civil_status ?: 'Single'),
            'hw_nationality' => (string) ($worker->nationality ?: 'Filipino'),
            'hw_mobile' => (string) $worker->mobile_number,
            'hw_email' => (string) $worker->email,
            'hw_house_no' => (string) $worker->house_no,
            'hw_street' => (string) $worker->street,
            'hw_purok_zone' => (string) $worker->purok_zone,
            'hw_barangay' => (string) $worker->barangay,
            'hw_municipality' => (string) $worker->municipality_city,
            'hw_province' => (string) $worker->province,
            'hw_zip' => (string) $worker->zip_code,
            'hw_role' => StaffRole::normalize($appointment?->role) ?? StaffRole::BHW,
            'hw_assigned_barangay' => (string) ($appointment?->assigned_barangay ?? 'La Medalla'),
            'hw_assigned_zone' => (string) ($appointment?->assigned_zone ?? 'Zone 1'),
            'hw_date_appointed' => $appointment?->date_appointed?->format('Y-m-d') ?? '2020-01-01',
            'hw_end_appointment' => $appointment?->end_of_appointment?->format('Y-m-d') ?? '2030-12-31',
            'hw_username' => (string) $worker->username,
            'hw_status' => StaffAccountStatus::ACTIVE,
        ], $overrides);
    }

    private function createErdStaff(string $email, string $username, string $role): User
    {
        $userId = (int) DB::table('user_management')->insertGetId([
            'first_name' => 'Erd',
            'middle_name' => 'Test',
            'last_name' => 'Staff',
            'sex' => 'Female',
            'date_of_birth' => '1990-02-02',
            'civil_status' => 'Single',
            'nationality' => 'Filipino',
            'mobile_number' => '09171234567',
            'email' => $email,
            'username' => $username,
            'house_no' => '12',
            'street' => 'Sampaguita St.',
            'purok_zone' => 'Zone 1',
            'barangay' => 'La Medalla',
            'municipality_city' => 'Iriga City',
            'province' => 'Camarines Sur',
            'zip_code' => '4431',
            'password' => 'hashed-placeholder',
            'status' => 'Active',
            'must_change_password' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'user_id');

        DB::table('worker_appointments')->insert([
            'user_id' => $userId,
            'role' => UserManagementErdMode::appointmentRoleForStorage($role),
            'assigned_barangay' => 'La Medalla',
            'assigned_zone' => 'Zone 1',
            'date_appointed' => '2020-01-15',
            'end_of_appointment' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($userId);
    }
}
