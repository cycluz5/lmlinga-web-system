<?php

namespace Tests\Feature;

use App\Http\Controllers\Chatbot\ResidentForgotPasswordController;
use App\Http\Controllers\Chatbot\ResidentRegistrationController;
use App\Http\Controllers\Chatbot\ResidentResetPasswordController;
use App\Http\Middleware\EnsureResidentChatbotAccount;
use App\Models\Announcement;
use App\Models\DeathRequest;
use App\Models\Household;
use App\Models\Resident;
use App\Models\ResidentAccount;
use App\Models\ResidentPasswordResetToken;
use App\Services\AnnouncementNotificationService;
use App\Support\AccountDisableReason;
use App\Support\LoginAttemptLockout;
use App\Support\ResidentAccountDisabler;
use App\Support\ResidentAccountUiCatalog;
use App\Support\ResidentAuthenticator;
use App\Support\StaffRole;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ClientTestingErdSchema;
use Tests\TestCase;

/**
 * Chatbot accounts of deceased residents: automatic disable on approval, enforcement, admin override.
 */
class DeceasedChatbotAccountTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Resident!Pass9';

    private const EMAIL = 'deceased.owner@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('death_certificates');
        Mail::fake();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
        RateLimiter::clear(LoginAttemptLockout::attemptsKey(LoginAttemptLockout::NAMESPACE_RESIDENT, self::EMAIL));
        RateLimiter::clear(LoginAttemptLockout::lockKey(LoginAttemptLockout::NAMESPACE_RESIDENT, self::EMAIL));
    }

    // ---- fixtures -------------------------------------------------------------------------------

    /** Zone 2 household with Kristine Reyes (MB-002), as in the other death tests. */
    private function makeResident(string $zone = 'Zone 2'): Resident
    {
        $household = Household::factory()->create(['household_no' => 'HH-151', 'zone' => $zone]);

        return Resident::factory()->create([
            'household_id' => $household->id,
            'member_no' => 'MB-002',
            'last_name' => 'Reyes',
            'first_name' => 'Kristine',
            'middle_name' => null,
            'relation' => 'Spouse',
            'sex' => 'Female',
            'birthday' => '1991-08-12',
            'relationship_status' => 'Married',
            'occupation' => 'Nurse',
        ]);
    }

    private function submitDeath(): DeathRequest
    {
        $this->actingAsStaff(StaffRole::BHW);
        $this->post(route('health-records.death.store', ['householdNo' => 'HH-151', 'memberId' => 'MB-002']), [
            'cause_of_death' => 'Cardiac arrest',
            'date_of_death' => '2026-07-12',
            'registry_no' => '2026-00123',
            'certificate_no' => 'DC-2026-00451',
            'death_certificate' => UploadedFile::fake()->create('certificate.pdf', 120, 'application/pdf'),
        ])->assertRedirect();

        return DeathRequest::query()->firstOrFail();
    }

    private function approve(DeathRequest $request)
    {
        $this->actingAsStaff(StaffRole::ADMIN);

        return $this->post(route('death-requests.approve', $request));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeAccount(array $overrides = []): ResidentAccount
    {
        return ResidentAccount::factory()->create(array_merge([
            'resident_id' => null,
            'first_name' => 'Maria',
            'middle_name' => 'L',
            'last_name' => 'Santos',
            'zone' => 'Zone 2',
            'email' => self::EMAIL,
            'password' => Hash::make(self::PASSWORD),
        ], $overrides));
    }

    /** Password-reset tables only exist in the ERD layout (account_id key), as in the registration tests. */
    private function erdAccountWithResetTable(): ResidentAccount
    {
        ClientTestingErdSchema::ensure();
        Schema::dropIfExists('resident_password_resets');
        Schema::create('resident_password_resets', function (Blueprint $t): void {
            $t->id('reset_id');
            $t->unsignedBigInteger('account_id');
            $t->string('reset_token');
            $t->timestamp('requested_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->boolean('is_used')->default(false);
            $t->timestamp('used_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        $account = new ResidentAccount([
            'first_name' => 'Maria',
            'middle_name' => 'L',
            'last_name' => 'Santos',
            'zone' => 'Zone 2',
            'email' => self::EMAIL,
            'password' => Hash::make(self::PASSWORD),
        ]);
        $account->save();

        return $account;
    }

    private function disabledAccount(): ResidentAccount
    {
        $account = $this->makeAccount();
        app(ResidentAccountDisabler::class)->disable($account, AccountDisableReason::DECEASED, null);

        return $account->fresh();
    }

    private function login(string $password = self::PASSWORD)
    {
        return $this->from(route('chatbot.login'))->post(route('chatbot.login.store'), [
            'email' => self::EMAIL,
            'password' => $password,
        ]);
    }

    // ---- automatic disable on approval ----------------------------------------------------------

    public function test_approval_disables_the_account_linked_by_resident_id(): void
    {
        $resident = $this->makeResident();
        $account = $this->makeAccount(['first_name' => 'Different', 'last_name' => 'Person'])->forceFill(['resident_id' => $resident->id]);
        $account->save();
        $request = $this->submitDeath();

        $this->approve($request)
            ->assertRedirect(route('death-requests.show', $request))
            ->assertSessionHas('status', fn (string $m): bool => str_contains($m, "The resident's chatbot account was disabled."));

        $account->refresh();
        $this->assertTrue($account->isDisabled());
        $this->assertSame('deceased', $account->disabled_reason);
        $this->assertNotNull($account->disabled_at);
        $this->assertNull($account->disabled_note);
    }

    public function test_approval_disables_an_unlinked_account_matching_name_and_zone(): void
    {
        $this->makeResident('Zone 2');
        $match = $this->makeAccount(['first_name' => '  KRISTINE ', 'last_name' => 'reyes', 'zone' => '2', 'email' => 'match@example.test']);
        $accented = $this->makeAccount(['first_name' => 'Kristíne', 'last_name' => 'Réyes', 'zone' => 'Zone 2', 'email' => 'accent@example.test']);
        $otherZone = $this->makeAccount(['first_name' => 'Kristine', 'last_name' => 'Reyes', 'zone' => 'Zone 3', 'email' => 'zone@example.test']);
        $otherName = $this->makeAccount(['first_name' => 'Kristina', 'last_name' => 'Reyes', 'zone' => 'Zone 2', 'email' => 'name@example.test']);
        $request = $this->submitDeath();

        $this->approve($request)->assertSessionHas('status', fn (string $m): bool => str_contains($m, '2 chatbot accounts were disabled'));

        foreach ([$match, $accented] as $account) {
            $account->refresh();
            $this->assertTrue($account->isDisabled());
            $this->assertSame('deceased', $account->disabled_reason);
            $this->assertSame('matched by name and zone', $account->disabled_note);
        }
        $this->assertFalse($otherZone->fresh()->isDisabled());
        $this->assertFalse($otherName->fresh()->isDisabled());
    }

    public function test_name_and_zone_match_never_touches_an_account_linked_to_someone_else(): void
    {
        $resident = $this->makeResident();
        $other = Resident::factory()->create(['household_id' => $resident->household_id]);
        $linkedElsewhere = $this->makeAccount(['first_name' => 'Kristine', 'last_name' => 'Reyes', 'zone' => 'Zone 2'])
            ->forceFill(['resident_id' => $other->id]);
        $linkedElsewhere->save();
        $request = $this->submitDeath();

        $this->approve($request);

        $this->assertFalse($linkedElsewhere->fresh()->isDisabled());
    }

    public function test_approval_without_any_account_succeeds_with_the_plain_message(): void
    {
        $this->makeResident();
        $request = $this->submitDeath();

        $this->approve($request)
            ->assertRedirect(route('death-requests.show', $request))
            ->assertSessionHas('status', 'Death record approved. The resident is now deceased.');

        $this->assertTrue($request->fresh()->isApproved());
    }

    public function test_approval_still_succeeds_when_the_disabler_throws(): void
    {
        $this->makeResident();
        $request = $this->submitDeath();
        $this->app->bind(ResidentAccountDisabler::class, static function (): never {
            throw new \RuntimeException('simulated failure');
        });

        $this->approve($request)
            ->assertRedirect(route('death-requests.show', $request))
            ->assertSessionHas('status', 'Death record approved. The resident is now deceased.');

        $this->assertTrue($request->fresh()->isApproved());
    }

    public function test_bulk_disabler_handles_several_residents_and_is_idempotent(): void
    {
        $first = $this->makeResident();
        $account = $this->makeAccount()->forceFill(['resident_id' => $first->id]);
        $account->save();
        $disabler = app(ResidentAccountDisabler::class);

        $this->assertSame([$account->getKey()], $disabler->disableForDeceasedResidents([$first, 999999], 7));
        $this->assertSame([], $disabler->disableForDeceasedResidents([$first->id], 7));
        $this->assertSame(7, (int) $account->fresh()->disabled_by);
    }

    // ---- enforcement -----------------------------------------------------------------------------

    public function test_disabled_account_cannot_log_in_and_fails_like_a_wrong_password(): void
    {
        $this->disabledAccount();

        $disabled = $this->login(self::PASSWORD);
        $disabled->assertRedirect(route('chatbot.login'))
            ->assertSessionHasErrors(['email' => LoginAttemptLockout::GENERIC_FAILURE]);
        $this->assertFalse((bool) session(ResidentAuthenticator::SESSION_LOGIN_ESTABLISHED));

        $wrong = $this->login('Wrong!Pass1');
        $wrong->assertSessionHasErrors(['email' => LoginAttemptLockout::GENERIC_FAILURE]);
        $this->assertSame(
            session('errors')->getBag('default')->first('email'),
            LoginAttemptLockout::GENERIC_FAILURE
        );
    }

    public function test_disabled_account_correct_password_counts_toward_lockout(): void
    {
        $this->disabledAccount();

        for ($i = 0; $i < LoginAttemptLockout::MAX_ATTEMPTS; $i++) {
            $this->login(self::PASSWORD);
        }

        $this->assertTrue(LoginAttemptLockout::isLocked(LoginAttemptLockout::NAMESPACE_RESIDENT, self::EMAIL));
    }

    public function test_logged_in_session_is_cut_off_on_the_next_request_with_a_generic_message(): void
    {
        $account = $this->makeAccount();
        $this->login()->assertRedirect(route('chatbot.main'));

        app(ResidentAccountDisabler::class)->disable($account, AccountDisableReason::DECEASED, null);

        $response = $this->get(route('chatbot.main'));
        $response->assertRedirect(route('chatbot.login'))
            ->assertSessionHasErrors(['email' => EnsureResidentChatbotAccount::UNAVAILABLE_MESSAGE]);
        $this->assertNull(session(ResidentAuthenticator::SESSION_ACCOUNT_ID));
        $this->assertStringNotContainsStringIgnoringCase(
            'deceased',
            EnsureResidentChatbotAccount::UNAVAILABLE_MESSAGE
        );
    }

    public function test_forgot_password_sends_no_mail_or_token_for_a_disabled_account(): void
    {
        $account = $this->erdAccountWithResetTable();
        app(ResidentAccountDisabler::class)->disable($account, AccountDisableReason::DECEASED, null);

        $this->from(route('chatbot.password.request'))
            ->post(route('chatbot.password.email'), ['email' => self::EMAIL])
            ->assertSessionHas('status', ResidentForgotPasswordController::STATUS_MESSAGE);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame(0, ResidentPasswordResetToken::query()->count());

        // Control: an enabled account does get the mail.
        $account->forceFill(['disabled_at' => null, 'disabled_reason' => null])->save();
        $this->post(route('chatbot.password.email'), ['email' => self::EMAIL]);
        $this->assertSame(1, ResidentPasswordResetToken::query()->count());
    }

    public function test_reset_password_is_rejected_for_a_disabled_account(): void
    {
        $account = $this->erdAccountWithResetTable();
        $plainToken = bin2hex(random_bytes(16));
        ResidentPasswordResetToken::query()->create([
            'account_id' => $account->getKey(),
            'reset_token' => Hash::make($plainToken),
            'requested_at' => now(),
            'expires_at' => now()->addHour(),
            'is_used' => false,
            'used_at' => null,
            'created_at' => now(),
        ]);
        app(ResidentAccountDisabler::class)->disable($account, AccountDisableReason::DECEASED, null);
        $hashBefore = $account->fresh()->password;

        $this->post(route('chatbot.password.update'), [
            'token' => $plainToken,
            'email' => self::EMAIL,
            'password' => 'Brand!New#Pass99',
            'password_confirmation' => 'Brand!New#Pass99',
        ])->assertSessionHasErrors(['email' => ResidentResetPasswordController::INVALID_LINK_MESSAGE]);

        $this->assertSame($hashBefore, $account->fresh()->password);
    }

    public function test_registration_with_a_disabled_accounts_email_is_neutral_and_creates_nothing(): void
    {
        $account = $this->disabledAccount();
        $before = ResidentAccount::query()->count();

        $this->post(route('chatbot.register.store'), [
            'first_name' => 'Ana',
            'middle_name' => 'B',
            'last_name' => 'Cruz',
            'zone' => '2',
            'email' => strtoupper(self::EMAIL),
        ])->assertRedirect(route('chatbot.login'))
            ->assertSessionHas('success', ResidentRegistrationController::NEUTRAL_MESSAGE);

        $this->assertSame($before, ResidentAccount::query()->count());
        Mail::assertNothingSent();
        $this->assertTrue(Hash::check(self::PASSWORD, $account->fresh()->password));
    }

    public function test_announcements_skip_disabled_accounts(): void
    {
        $household = Household::factory()->create(['zone' => 'Zone 1', 'household_no' => 'HH-ANN']);
        $alive = Resident::factory()->create(['household_id' => $household->getKey(), 'birthday' => '1990-01-01']);
        $gone = Resident::factory()->create(['household_id' => $household->getKey(), 'birthday' => '1991-01-01']);
        $aliveAccount = $this->makeAccount(['email' => 'alive@example.test'])->forceFill(['resident_id' => $alive->id]);
        $aliveAccount->save();
        $goneAccount = $this->makeAccount(['email' => 'gone@example.test'])->forceFill(['resident_id' => $gone->id]);
        $goneAccount->save();
        app(ResidentAccountDisabler::class)->disable($goneAccount, AccountDisableReason::DECEASED, null);

        $announcement = Announcement::factory()->create([
            'target_group' => Announcement::TARGET_ALL,
            'zones' => null,
            'age_presets' => null,
            'age_min_months' => null,
            'age_max_months' => null,
        ]);

        $ids = app(AnnouncementNotificationService::class)->recipientAccountIds($announcement);

        $this->assertSame([$aliveAccount->getKey()], $ids->all());
    }

    // ---- admin manual option ---------------------------------------------------------------------

    public function test_admin_can_disable_and_restore_by_hand(): void
    {
        $account = $this->makeAccount();
        $id = ResidentAccountUiCatalog::publicId($account->getKey());
        $this->actingAsStaff(StaffRole::ADMIN);

        $this->post(route('user-management.residents.disable', ['id' => $id]), [
            'reason' => 'admin',
            'note' => 'Requested by family',
        ])->assertRedirect(route('user-management.residents.view', ['id' => $id]))
            ->assertSessionHas('status', 'Resident account disabled.');

        $account->refresh();
        $this->assertTrue($account->isDisabled());
        $this->assertSame('admin', $account->disabled_reason);
        $this->assertSame('Requested by family', $account->disabled_note);

        $this->post(route('user-management.residents.restore', ['id' => $id]))
            ->assertRedirect(route('user-management.residents.view', ['id' => $id]))
            ->assertSessionHas('status', 'Resident account restored.');

        $account->refresh();
        $this->assertFalse($account->isDisabled());
        $this->assertNull($account->disabled_reason);
        $this->assertNull($account->disabled_note);
    }

    public function test_disable_validates_the_reason_and_note(): void
    {
        $account = $this->makeAccount();
        $id = ResidentAccountUiCatalog::publicId($account->getKey());
        $this->actingAsStaff(StaffRole::ADMIN);

        $this->post(route('user-management.residents.disable', ['id' => $id]), ['reason' => 'bogus'])
            ->assertSessionHasErrors('reason');
        $this->post(route('user-management.residents.disable', ['id' => $id]), ['reason' => 'admin', 'note' => str_repeat('x', 256)])
            ->assertSessionHasErrors('note');

        $this->assertFalse($account->fresh()->isDisabled());
    }

    public function test_disable_and_restore_are_admin_only_and_throttled(): void
    {
        $account = $this->makeAccount();
        $id = ResidentAccountUiCatalog::publicId($account->getKey());

        $this->post(route('user-management.residents.disable', ['id' => $id]), ['reason' => 'admin'])
            ->assertRedirect(route('login'));

        $this->actingAsStaff(StaffRole::BHW);
        $this->post(route('user-management.residents.disable', ['id' => $id]), ['reason' => 'admin'])->assertForbidden();
        $this->post(route('user-management.residents.restore', ['id' => $id]))->assertForbidden();
        $this->assertFalse($account->fresh()->isDisabled());

        foreach (['user-management.residents.disable', 'user-management.residents.restore'] as $name) {
            $this->assertContains('throttle:6,1', Route::getRoutes()->getByName($name)->gatherMiddleware());
        }
    }

    public function test_restore_is_refused_for_an_account_linked_to_a_resident_with_an_approved_death(): void
    {
        $resident = $this->makeResident();
        $account = $this->makeAccount()->forceFill(['resident_id' => $resident->id]);
        $account->save();
        $request = $this->submitDeath();
        $this->approve($request);
        $this->assertTrue($account->fresh()->isDisabled());

        $id = ResidentAccountUiCatalog::publicId($account->getKey());
        $this->post(route('user-management.residents.restore', ['id' => $id]))
            ->assertRedirect(route('user-management.residents.view', ['id' => $id]))
            ->assertSessionHasErrors('restore');

        $this->assertTrue($account->fresh()->isDisabled());
    }

    public function test_restore_is_allowed_for_a_name_matched_unlinked_account(): void
    {
        $this->makeResident();
        $account = $this->makeAccount(['first_name' => 'Kristine', 'last_name' => 'Reyes', 'zone' => 'Zone 2']);
        $request = $this->submitDeath();
        $this->approve($request);
        $this->assertTrue($account->fresh()->isDisabled());

        $id = ResidentAccountUiCatalog::publicId($account->getKey());
        $this->post(route('user-management.residents.restore', ['id' => $id]))
            ->assertSessionHas('status', 'Resident account restored.');

        $this->assertFalse($account->fresh()->isDisabled());
    }

    // ---- UI --------------------------------------------------------------------------------------

    public function test_residents_tab_shows_status_chips_and_filter(): void
    {
        $this->makeAccount(['email' => 'active@example.test']);
        $deceased = $this->makeAccount(['email' => 'dead@example.test']);
        $admin = $this->makeAccount(['email' => 'adm@example.test']);
        $disabler = app(ResidentAccountDisabler::class);
        $disabler->disable($deceased, AccountDisableReason::DECEASED, null);
        $disabler->disable($admin, AccountDisableReason::ADMIN, null);

        $this->actingAsStaff(StaffRole::ADMIN);
        $html = $this->get(route('user-management.index', ['tab' => 'residents']))->assertOk()->getContent();

        $this->assertStringContainsString('>Status</th>', $html);
        $this->assertStringContainsString('lml-ra-status--active', $html);
        $this->assertStringContainsString('lml-ra-status--deceased', $html);
        $this->assertStringContainsString('lml-ra-status--disabled', $html);
        $this->assertStringContainsString('Disabled — Deceased', $html);
        $this->assertStringContainsString('data-resident-status-filter', $html);
        $this->assertStringContainsString('data-resident-status="disabled"', $html);
        $this->assertStringContainsString('data-resident-status="active"', $html);
    }

    public function test_view_page_shows_disable_and_restore_controls_and_edit_shows_status(): void
    {
        $account = $this->makeAccount();
        $id = ResidentAccountUiCatalog::publicId($account->getKey());
        $this->actingAsStaff(StaffRole::ADMIN);

        $active = $this->get(route('user-management.residents.view', ['id' => $id]))->assertOk()->getContent();
        $this->assertStringContainsString(route('user-management.residents.disable', ['id' => $id]), $active);
        $this->assertStringContainsString('Account owner is deceased', $active);
        $this->assertStringContainsString('Other / admin decision', $active);
        $this->assertStringNotContainsString(route('user-management.residents.restore', ['id' => $id]), $active);

        app(ResidentAccountDisabler::class)->disable($account, AccountDisableReason::DECEASED, null, '<b>x</b>');

        $disabled = $this->get(route('user-management.residents.view', ['id' => $id]))->assertOk()->getContent();
        $this->assertStringContainsString('Disabled — Deceased', $disabled);
        $this->assertStringContainsString('Disabled on '.now()->format('F j, Y').' (Deceased)', $disabled);
        $this->assertStringContainsString(route('user-management.residents.restore', ['id' => $id]), $disabled);
        $this->assertStringNotContainsString(route('user-management.residents.disable', ['id' => $id]), $disabled);

        $this->get(route('user-management.residents.edit', ['id' => $id]))
            ->assertOk()
            ->assertSee('Account status (read-only)')
            ->assertSee('Disabled — Deceased');
    }

    public function test_approval_page_mentions_the_automatic_account_disable(): void
    {
        $this->makeResident();
        $request = $this->submitDeath();

        $this->actingAsStaff(StaffRole::ADMIN);
        $this->get(route('death-requests.show', $request))
            ->assertOk()
            ->assertSee('If this resident has a chatbot account, it will be disabled automatically.');
    }

    // ---- command ---------------------------------------------------------------------------------

    public function test_artisan_command_is_a_dry_run_unless_applied(): void
    {
        $resident = $this->makeResident();
        $account = $this->makeAccount()->forceFill(['resident_id' => $resident->id]);
        $account->save();
        $request = $this->submitDeath();
        $request->forceFill(['status' => DeathRequest::STATUS_APPROVED])->save();

        $this->artisan('accounts:disable-deceased')->expectsOutputToContain('1 account(s) would be disabled')->assertSuccessful();
        $this->assertFalse($account->fresh()->isDisabled());

        $this->artisan('accounts:disable-deceased', ['--apply' => true])->expectsOutputToContain('1 account(s) disabled')->assertSuccessful();
        $this->assertTrue($account->fresh()->isDisabled());
    }

    // ---- migration -------------------------------------------------------------------------------

    public function test_migration_is_idempotent_and_works_with_erd_names(): void
    {
        $migration = require base_path('database/migrations/2026_12_16_100000_add_account_disable_columns.php');

        $migration->up();
        $migration->up();
        foreach (['disabled_at', 'disabled_reason', 'disabled_by', 'disabled_note'] as $column) {
            $this->assertTrue(Schema::hasColumn('resident_accounts', $column), $column);
        }
        foreach (['deactivated_at', 'deactivated_reason', 'deactivated_by'] as $column) {
            $this->assertTrue(Schema::hasColumn('users', $column), $column);
        }

        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('resident_accounts', 'disabled_at'));
        $this->assertFalse(Schema::hasColumn('users', 'deactivated_at'));
        $migration->up();

        ClientTestingErdSchema::ensure();
        $migration->down();
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('resident_accounts', 'account_id'));
        $this->assertTrue(Schema::hasColumn('resident_accounts', 'disabled_note'));
        $this->assertTrue(Schema::hasTable('user_management'));
        foreach (['deactivated_at', 'deactivated_reason', 'deactivated_by'] as $column) {
            $this->assertTrue(Schema::hasColumn('user_management', $column), $column);
        }
    }
}
