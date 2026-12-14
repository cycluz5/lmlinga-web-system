<?php

namespace App\Http\Middleware;

use App\Models\ResidentAccount;
use App\Support\ResidentAuthenticator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate chatbot resident routes using the target resident session contract.
 * Does not use the staff web guard.
 */
class EnsureResidentChatbotAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $accountId = $request->session()->get(ResidentAuthenticator::SESSION_ACCOUNT_ID);

        if ($accountId === null || $accountId === '') {
            return redirect()->route('chatbot.login');
        }

        $account = ResidentAccount::query()->find($accountId);

        if ($account === null) {
            ResidentAuthenticator::clearSession();

            return redirect()->route('chatbot.login');
        }

        // A temporary password that expired during a live session ends the session.
        if ($account->temporaryPasswordExpired()) {
            ResidentAuthenticator::clearSession();

            return redirect()->route('chatbot.login');
        }

        // Forced change: nothing else is reachable until the resident has set their own password.
        if ($account->holdsTemporaryPassword() && ! $request->routeIs('chatbot.password.change', 'chatbot.password.change.update')) {
            if ($request->expectsJson()) {
                abort(403, 'You must change your temporary password first.');
            }

            return redirect()->route('chatbot.password.change');
        }

        $request->attributes->set('residentAccount', $account);

        return $next($request);
    }
}
