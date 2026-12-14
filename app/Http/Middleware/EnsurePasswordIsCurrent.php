<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Offline\OfflineSyncException;
use App\Support\StaffAuthenticator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a system-issued temporary password from being used for anything except replacing it.
 *
 * Password changes stay voluntary for every staff account EXCEPT one that still holds a temporary password
 * (temp_password_issued_at set: new account or admin-sent new temporary password). Such a session is signed
 * in, but every route behind this middleware redirects to the change-password page (JSON/offline requests
 * get a 403) until the password has been replaced. If the temporary password has expired in the meantime,
 * the session is ended.
 *
 * Legacy accounts (temp_password_issued_at NULL) are never forced, even when must_change_password is true.
 */
class EnsurePasswordIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $user->holdsTemporaryPassword()) {
            return $next($request);
        }

        $wantsJson = $request->is('offline') || $request->is('offline/*') || $request->expectsJson();

        if ($user->temporaryPasswordExpired()) {
            StaffAuthenticator::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($wantsJson) {
                throw OfflineSyncException::accountInactive();
            }

            return redirect()->route('login');
        }

        if ($wantsJson) {
            throw OfflineSyncException::accountInactive();
        }

        return redirect()->route('password.change.required');
    }
}
