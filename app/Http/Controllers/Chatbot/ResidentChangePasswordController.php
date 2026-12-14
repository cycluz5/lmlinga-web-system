<?php

namespace App\Http\Controllers\Chatbot;

use App\Http\Controllers\Controller;
use App\Models\ResidentAccount;
use App\Support\StrongPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * First-login password change for residents who signed in with an emailed temporary password.
 * Reachable only inside the resident session (resident.chatbot), which lets this page through while the change is pending.
 */
class ResidentChangePasswordController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        if (! $this->account($request)->holdsTemporaryPassword()) {
            return redirect()->route('chatbot.main');
        }

        return view('pages.chatbot.change-password');
    }

    public function update(Request $request): RedirectResponse
    {
        $account = $this->account($request);

        if (! $account->holdsTemporaryPassword()) {
            return redirect()->route('chatbot.main');
        }

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => StrongPassword::laravelRules(),
        ]);

        if (! Hash::check($validated['current_password'], (string) $account->password)) {
            return back()->withErrors(['current_password' => 'The temporary password is incorrect.']);
        }

        if (hash_equals($validated['current_password'], $validated['password'])) {
            return back()->withErrors(['password' => 'Choose a new password that is different from the temporary password.']);
        }

        $account->password = $validated['password'];
        $account->clearTemporaryPassword();
        $account->save();

        $request->session()->regenerate();

        return redirect()->route('chatbot.main')->with('status', 'Your password has been changed.');
    }

    private function account(Request $request): ResidentAccount
    {
        /** @var ResidentAccount $account */
        $account = $request->attributes->get('residentAccount');

        return $account;
    }
}
