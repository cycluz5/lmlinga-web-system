<?php

namespace App\Http\Controllers\Chatbot;

use App\Http\Controllers\Controller;
use App\Mail\ResidentTemporaryPasswordMail;
use App\Models\ResidentAccount;
use App\Support\TemporaryPassword;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Resident self-registration. No password is chosen here: the system generates a temporary password,
 * emails it once, and the resident sets their own password at first login.
 *
 * The response is identical for new and already-registered emails so the form cannot be used to
 * find out who has an account.
 */
class ResidentRegistrationController extends Controller
{
    public const NEUTRAL_MESSAGE = 'If this email can be registered, a temporary password has been sent. Check your inbox.';

    public const DELIVERY_ERROR = 'We could not complete your registration right now. Please try again later.';

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'zone' => ['required', 'in:1,2,3,4,5'],
            'email' => ['required', 'email', 'max:150'],
        ]);

        $existing = ResidentAccount::query()
            ->whereRaw('LOWER(email) = ?', [$validated['email']])
            ->first();

        if ($existing === null) {
            return $this->createAccount($request, $validated);
        }

        // A disabled account behaves like an already-registered email: nothing is created, sent or reissued.
        if ($existing->isDisabled()) {
            return $this->neutral();
        }

        // Registered with a normal password, or the temporary password is still valid: do nothing.
        if (! $existing->temporaryPasswordExpired()) {
            return $this->neutral();
        }

        return $this->reissue($request, $existing);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function createAccount(Request $request, array $validated): RedirectResponse
    {
        $plain = TemporaryPassword::generate();

        try {
            $account = new ResidentAccount([
                'first_name' => $validated['first_name'],
                'middle_name' => $validated['middle_name'],
                'last_name' => $validated['last_name'],
                'zone_purok' => $validated['zone'],
                'email' => $validated['email'],
            ]);
            $account->issueTemporaryPassword($plain);
            $account->save();
        } catch (QueryException) {
            // Lost a race with a parallel registration of the same email: treat as already registered.
            return $this->neutral();
        }

        try {
            $this->sendMail($account, $plain);
        } catch (Throwable $e) {
            Log::warning('resident.temp_password.mail_failed', [
                'account_id' => $account->getKey(),
                'reason' => 'create',
                'exception' => $e::class,
            ]);
            $account->delete();

            return back()->withInput($request->only('first_name', 'middle_name', 'last_name', 'zone', 'email'))
                ->withErrors(['email' => self::DELIVERY_ERROR]);
        }

        Log::info('resident.temp_password.issued', ['account_id' => $account->getKey(), 'reason' => 'create']);

        return $this->neutral();
    }

    private function reissue(Request $request, ResidentAccount $account): RedirectResponse
    {
        $previous = [
            'password' => $account->getRawOriginal('password'),
            'temp_password_issued_at' => $account->getRawOriginal('temp_password_issued_at'),
            'temp_password_expires_at' => $account->getRawOriginal('temp_password_expires_at'),
        ];

        $plain = TemporaryPassword::generate();
        $account->issueTemporaryPassword($plain);
        $account->save();

        try {
            $this->sendMail($account, $plain);
        } catch (Throwable $e) {
            Log::warning('resident.temp_password.mail_failed', [
                'account_id' => $account->getKey(),
                'reason' => 'reissue',
                'exception' => $e::class,
            ]);
            // Put the old (expired) values back; the undelivered password must not stay valid.
            $account->getConnection()->table($account->getTable())
                ->where($account->getKeyName(), $account->getKey())
                ->update($previous);

            return back()->withInput($request->only('first_name', 'middle_name', 'last_name', 'zone', 'email'))
                ->withErrors(['email' => self::DELIVERY_ERROR]);
        }

        Log::info('resident.temp_password.issued', ['account_id' => $account->getKey(), 'reason' => 'reissue']);

        return $this->neutral();
    }

    private function sendMail(ResidentAccount $account, string $plain): void
    {
        Mail::to((string) $account->email)->send(new ResidentTemporaryPasswordMail(
            residentName: trim($account->first_name.' '.$account->last_name),
            temporaryPassword: $plain,
            loginUrl: route('chatbot.login'),
            expiryHours: TemporaryPassword::expiryHours(),
        ));
    }

    private function neutral(): RedirectResponse
    {
        return redirect()->route('chatbot.login')->with('success', self::NEUTRAL_MESSAGE);
    }
}
