<?php

namespace Tests\Feature;

use App\Http\Controllers\Chatbot\ResidentRegistrationController;
use App\Mail\ResidentTemporaryPasswordMail;
use App\Models\ResidentAccount;
use App\Support\LoginAttemptLockout;
use App\Support\ResidentAuthenticator;
use App\Support\StrongPassword;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ClientTestingErdSchema;
use Tests\TestCase;

class ResidentTemporaryPasswordRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'temp.resident@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
        Mail::fake();
        ClientTestingErdSchema::ensure();
        RateLimiter::clear(LoginAttemptLockout::attemptsKey(LoginAttemptLockout::NAMESPACE_RESIDENT, self::EMAIL));
        RateLimiter::clear(LoginAttemptLockout::lockKey(LoginAttemptLockout::NAMESPACE_RESIDENT, self::EMAIL));
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function register(array $overrides = [])
    {
        return $this->post(route('chatbot.register.store'), array_merge([
            'first_name' => 'Ana',
            'middle_name' => 'B',
            'last_name' => 'Cruz',
            'zone' => '2',
            'email' => self::EMAIL,
        ], $overrides));
    }

    public function test_registration_requires_a_middle_name(): void
    {
        $this->register(['middle_name' => ''])->assertSessionHasErrors('middle_name');
        $this->register(['middle_name' => '   '])->assertSessionHasErrors('middle_name');

        $this->assertSame(0, ResidentAccount::query()->where('email', self::EMAIL)->count());
        Mail::assertNothingSent();
    }

    private function mailedPassword(): string
    {
        $password = null;
        Mail::assertSent(ResidentTemporaryPasswordMail::class, function (ResidentTemporaryPasswordMail $mail) use (&$password) {
            $html = $mail->render();
            preg_match('/Temporary password: <strong>(.*?)<\/strong>/s', $html, $m);
            $password = html_entity_decode($m[1] ?? '', ENT_QUOTES);

            return true;
        });

        return (string) $password;
    }

    private function account(): ResidentAccount
    {
        return ResidentAccount::query()->where('email', self::EMAIL)->firstOrFail();
    }

    private function login(string $password)
    {
        return $this->post(route('chatbot.login.store'), ['email' => self::EMAIL, 'password' => $password]);
    }

    public function test_new_email_creates_account_with_mailed_temporary_password(): void
    {
        $this->register()
            ->assertRedirect(route('chatbot.login'))
            ->assertSessionHas('success', ResidentRegistrationController::NEUTRAL_MESSAGE);

        Mail::assertSent(ResidentTemporaryPasswordMail::class, 1);
        Mail::assertSent(ResidentTemporaryPasswordMail::class, fn ($m) => $m->hasTo(self::EMAIL));

        $plain = $this->mailedPassword();
        $account = $this->account();

        $this->assertTrue(StrongPassword::meetsRequirements($plain));
        $this->assertNotSame($plain, (string) $account->getRawOriginal('password'));
        $this->assertTrue(Hash::check($plain, (string) $account->password));
        $this->assertTrue($account->must_change_password);
        $this->assertNotNull($account->temp_password_issued_at);
        $this->assertEqualsWithDelta(
            now()->addHours(24)->getTimestamp(),
            $account->temp_password_expires_at->getTimestamp(),
            120
        );
    }

    public function test_response_is_identical_for_new_and_existing_emails(): void
    {
        $new = $this->register();
        $existing = $this->register();

        $this->assertSame($new->headers->get('Location'), $existing->headers->get('Location'));
        $this->assertSame(session('success'), ResidentRegistrationController::NEUTRAL_MESSAGE);
        $existing->assertSessionHasNoErrors();
    }

    public function test_existing_account_with_normal_password_is_unchanged_and_gets_no_mail(): void
    {
        $this->register();
        $account = $this->account();
        $account->clearTemporaryPassword();
        $account->password = 'MyOwnPassw0rd!';
        $account->save();
        $hashBefore = (string) $account->fresh()->getRawOriginal('password');
        Mail::fake();

        $this->register()->assertRedirect(route('chatbot.login'))->assertSessionHasNoErrors();

        Mail::assertNothingSent();
        $this->assertSame($hashBefore, (string) $this->account()->getRawOriginal('password'));
        $this->assertSame(1, ResidentAccount::query()->count());
    }

    public function test_unexpired_unused_account_is_not_reissued(): void
    {
        $this->register();
        $hashBefore = (string) $this->account()->getRawOriginal('password');
        Mail::fake();

        $this->register();

        Mail::assertNothingSent();
        $this->assertSame($hashBefore, (string) $this->account()->getRawOriginal('password'));
    }

    public function test_expired_unused_account_is_reissued(): void
    {
        $this->register();
        $old = $this->mailedPassword();
        $this->account()->forceFill(['temp_password_expires_at' => now()->subMinute()])->save();
        Mail::fake();

        $this->register()->assertRedirect(route('chatbot.login'));

        Mail::assertSent(ResidentTemporaryPasswordMail::class, 1);
        $new = $this->mailedPassword();
        $account = $this->account();
        $this->assertNotSame($old, $new);
        $this->assertTrue(Hash::check($new, (string) $account->password));
        $this->assertFalse(Hash::check($old, (string) $account->password));
        $this->assertTrue($account->temp_password_expires_at->isFuture());
        $this->assertSame(1, ResidentAccount::query()->count());
    }

    public function test_mail_failure_leaves_no_account_and_shows_generic_error(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->from(route('chatbot.register'))->register()
            ->assertRedirect(route('chatbot.register'))
            ->assertSessionHasErrors(['email' => ResidentRegistrationController::DELIVERY_ERROR]);

        $this->assertSame(0, ResidentAccount::query()->count());
    }

    public function test_registration_validates_names_zone_and_email_format(): void
    {
        $this->register(['first_name' => '', 'zone' => '9', 'email' => 'not-an-email'])
            ->assertSessionHasErrors(['first_name', 'zone', 'email']);

        $this->assertSame(0, ResidentAccount::query()->count());
    }

    public function test_temporary_password_login_forces_change_on_every_resident_route(): void
    {
        $this->register();
        $plain = $this->mailedPassword();

        $this->login($plain)->assertRedirect(route('chatbot.main'));
        $this->assertTrue((bool) session(ResidentAuthenticator::SESSION_LOGIN_ESTABLISHED));

        foreach ([
            route('chatbot.main'),
            route('chatbot.household.verification'),
            route('chatbot.household.verification.otp-method'),
        ] as $url) {
            $this->get($url)->assertRedirect(route('chatbot.password.change'));
        }

        $this->postJson(route('chatbot.notifications.read', ['notificationId' => 1]))->assertForbidden();
        $this->get(route('chatbot.password.change'))->assertOk();
    }

    public function test_login_redirects_straight_to_change_page_target_chain(): void
    {
        $this->register();
        $plain = $this->mailedPassword();

        $this->login($plain);
        $this->followingRedirects()->get(route('chatbot.main'))->assertSee('Set Your Password');
    }

    public function test_change_page_rejects_same_and_weak_passwords_then_accepts_a_strong_one(): void
    {
        $this->register();
        $plain = $this->mailedPassword();
        $this->login($plain);
        $url = route('chatbot.password.change.update');

        $this->from(route('chatbot.password.change'))->post($url, [
            'password' => $plain,
            'password_confirmation' => $plain,
        ])->assertSessionHasErrors('password');

        $this->post($url, [
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])->assertSessionHasErrors('password');

        $this->assertTrue($this->account()->must_change_password);

        $this->post($url, [
            'password' => 'BrandNewPassw0rd!',
            'password_confirmation' => 'BrandNewPassw0rd!',
        ])->assertRedirect(route('chatbot.main'));

        $account = $this->account();
        $this->assertFalse($account->must_change_password);
        $this->assertNull($account->temp_password_issued_at);
        $this->assertNull($account->temp_password_expires_at);
        $this->assertTrue(Hash::check('BrandNewPassw0rd!', (string) $account->password));

        $this->get(route('chatbot.main'))->assertOk();
        $this->get(route('chatbot.password.change'))->assertRedirect(route('chatbot.main'));
    }

    public function test_change_page_does_not_ask_for_the_temporary_password_again(): void
    {
        $this->register();
        $plain = $this->mailedPassword();
        $this->login($plain);

        $html = $this->get(route('chatbot.password.change'))->assertOk()->getContent();

        $this->assertStringNotContainsString('current_password', $html);
        $this->assertStringNotContainsString('Temporary Password', $html);
        $this->assertStringContainsString('New Password', $html);
        $this->assertStringContainsString('Confirm Password', $html);
    }

    public function test_expired_temporary_password_cannot_log_in_and_counts_toward_lockout(): void
    {
        $this->register();
        $plain = $this->mailedPassword();
        $this->account()->forceFill(['temp_password_expires_at' => now()->subMinute()])->save();

        for ($i = 1; $i <= 4; $i++) {
            $this->from(route('chatbot.login'))->login($plain)
                ->assertRedirect(route('chatbot.login'))
                ->assertSessionHasErrors(['email' => LoginAttemptLockout::GENERIC_FAILURE]);
        }

        $this->login($plain)->assertSessionHasErrors(['email' => LoginAttemptLockout::MESSAGE]);
        $this->assertFalse((bool) session(ResidentAuthenticator::SESSION_LOGIN_ESTABLISHED));
    }

    public function test_registration_post_is_throttled(): void
    {
        RateLimiter::clear('resident-register|127.0.0.1|'.self::EMAIL);

        for ($i = 0; $i < 5; $i++) {
            $this->register()->assertRedirect(route('chatbot.login'));
        }

        $this->register()->assertStatus(429);
    }

    public function test_registration_verification_routes_are_gone_and_household_otp_routes_remain(): void
    {
        $names = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->getName())->filter()->all();

        foreach ($names as $name) {
            $this->assertStringStartsNotWith('chatbot.register.verify', $name);
        }
        $this->assertContains('chatbot.register.store', $names);
        $this->assertContains('chatbot.household.verification.sms', $names);
        $this->assertContains('chatbot.household.verification.otp-method', $names);
    }

    public function test_password_reset_clears_temporary_markers(): void
    {
        $this->register();
        $account = $this->account();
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
        $token = 'reset-token-123';
        DB::table('resident_password_resets')->insert([
            'account_id' => $account->account_id,
            'reset_token' => Hash::make($token),
            'requested_at' => now(),
            'expires_at' => now()->addHour(),
            'is_used' => false,
            'created_at' => now(),
        ]);

        $this->post(route('chatbot.password.update'), [
            'token' => $token,
            'email' => self::EMAIL,
            'password' => 'ResetPassw0rd!xyz',
            'password_confirmation' => 'ResetPassw0rd!xyz',
        ])->assertRedirect(route('chatbot.login'));

        $account = $this->account();
        $this->assertFalse($account->holdsTemporaryPassword());
        $this->assertNull($account->temp_password_expires_at);
        $this->assertTrue(Hash::check('ResetPassw0rd!xyz', (string) $account->password));
        $this->login('ResetPassw0rd!xyz')->assertRedirect(route('chatbot.main'));
        $this->get(route('chatbot.main'))->assertOk();
    }
}
