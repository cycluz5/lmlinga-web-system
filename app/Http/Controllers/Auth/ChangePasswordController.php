<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\StrongPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class ChangePasswordController extends Controller
{
    public function show(): View|RedirectResponse
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return redirect()->route('login');
        }

        return view('pages.auth.change-password');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return redirect()->route('login');
        }

        $validated = $request->validate([
            'new_password' => StrongPassword::laravelRules(true),
        ], [
            'new_password.required' => 'New Password is required.',
            'new_password.confirmed' => 'Password and Confirm New Password must match.',
        ]);

        $holdsTemporary = $user->holdsTemporaryPassword();

        // The replacement for a temporary password must be a genuinely new password.
        if ($holdsTemporary && Hash::check($validated['new_password'], (string) $user->password)) {
            return back()->withErrors([
                'new_password' => 'Your new password must be different from the temporary password.',
            ]);
        }

        $changes = [
            'password' => $validated['new_password'],
            'must_change_password' => false,
        ];
        // Replacing a system-issued temporary password also ends the first-login requirement.
        foreach (['temp_password_issued_at', 'temp_password_expires_at'] as $column) {
            if (Schema::hasColumn($user->getTable(), $column)) {
                $changes[$column] = null;
            }
        }

        $user->forceFill($changes)->save();

        if ($holdsTemporary) {
            $this->endOtherSessions($user, $request);
        }

        return redirect()
            ->route('profile.show')
            ->with('status', 'Your password has been updated.');
    }

    /**
     * Sign this account out everywhere else (database session driver only; the current session stays).
     */
    private function endOtherSessions(User $user, Request $request): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        $table = (string) config('session.table', 'sessions');
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id')) {
            return;
        }

        DB::connection(config('session.connection'))
            ->table($table)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('id', '!=', $request->session()->getId())
            ->delete();
    }
}
