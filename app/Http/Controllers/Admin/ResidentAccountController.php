<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateResidentAccountRequest;
use App\Support\AccountDisableReason;
use App\Support\AccountRestoreRefused;
use App\Support\ResidentAccountDisabler;
use App\Support\ResidentAccountUiCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin User Management → Residents tab (portal accounts only).
 * Does not mutate official residents / chatbot auth flows.
 */
class ResidentAccountController extends Controller
{
    public function show(string $id): View|RedirectResponse
    {
        if (preg_match('/^res-\d+$/', $id) === 1) {
            return redirect()->route('household-requests.view', ['id' => $id], 301);
        }

        $resident = ResidentAccountUiCatalog::find($id);

        return view('pages.user-management.residents.view', [
            'active' => 'user-management',
            'pageTitle' => 'Resident Information',
            'pageSubtitle' => 'Manage user accounts and access permissions.',
            'residentId' => $id,
            'demoResident' => $resident,
        ]);
    }

    public function edit(string $id): View
    {
        $resident = ResidentAccountUiCatalog::find($id);

        return view('pages.user-management.residents.edit', [
            'active' => 'user-management',
            'pageTitle' => 'Edit Resident Information',
            'pageSubtitle' => 'Manage user accounts and access permissions.',
            'residentId' => $id,
            'demoResident' => $resident,
        ]);
    }

    public function update(UpdateResidentAccountRequest $request, string $id): RedirectResponse
    {
        $account = ResidentAccountUiCatalog::findAccount($id);
        if ($account === null) {
            abort(404, 'Resident account not found.');
        }

        // Safe portal metadata only — never relink resident_id or touch password.
        $account->fill($request->safeAccountAttributes());
        $account->save();

        return redirect()
            ->route('user-management.residents.view', ['id' => ResidentAccountUiCatalog::publicId($account->getKey())])
            ->with('status', 'Resident account updated successfully.');
    }

    public function disable(Request $request, string $id, ResidentAccountDisabler $disabler): RedirectResponse
    {
        $account = ResidentAccountUiCatalog::findAccount($id);
        if ($account === null) {
            abort(404, 'Resident account not found.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', Rule::in(AccountDisableReason::all())],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $actorId = Auth::id();
        $changed = $disabler->disable(
            $account,
            (string) $validated['reason'],
            is_numeric($actorId) ? (int) $actorId : null,
            $validated['note'] ?? null,
        );

        return redirect()
            ->route('user-management.residents.view', ['id' => ResidentAccountUiCatalog::publicId($account->getKey())])
            ->with('status', $changed ? 'Resident account disabled.' : 'Resident account is already disabled.');
    }

    public function restore(string $id, ResidentAccountDisabler $disabler): RedirectResponse
    {
        $account = ResidentAccountUiCatalog::findAccount($id);
        if ($account === null) {
            abort(404, 'Resident account not found.');
        }

        $back = redirect()->route('user-management.residents.view', ['id' => ResidentAccountUiCatalog::publicId($account->getKey())]);

        try {
            $actorId = Auth::id();
            $disabler->restore($account, is_numeric($actorId) ? (int) $actorId : null);
        } catch (AccountRestoreRefused $e) {
            return $back->withErrors(['restore' => $e->getMessage()]);
        }

        return $back->with('status', 'Resident account restored.');
    }

    public function destroy(string $id): RedirectResponse
    {
        $account = ResidentAccountUiCatalog::findAccount($id);
        if ($account === null) {
            abort(404, 'Resident account not found.');
        }

        $account->delete();

        return redirect()
            ->route('user-management.index', ['tab' => 'residents'])
            ->with('status', 'Resident account deleted successfully.');
    }
}
