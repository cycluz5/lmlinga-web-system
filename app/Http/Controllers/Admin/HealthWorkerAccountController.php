<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreHealthWorkerRequest;
use App\Http\Requests\Admin\UpdateHealthWorkerRequest;
use App\Models\User;
use App\Services\HealthWorkerAccountService;
use App\Support\AccountDisableReason;
use App\Support\HealthWorkerUiCatalog;
use App\Support\Offline\OfflineFieldHasher;
use App\Support\ResidentAccountUiCatalog;
use App\Support\TemporaryPassword;
use App\Support\UserManagementErdMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class HealthWorkerAccountController extends Controller
{
    public function __construct(
        private readonly HealthWorkerAccountService $accounts,
    ) {}

    public function index(): View
    {
        $workers = HealthWorkerUiCatalog::all();
        $residentAccounts = ResidentAccountUiCatalog::all();
        $isResidents = request()->query('tab') === 'residents';

        return view('pages.user-management.index', [
            'active' => 'user-management',
            'pageTitle' => 'User Management',
            'pageSubtitle' => $isResidents
                ? 'Manage user accounts and access permissions.'
                : 'Manage accounts of the Barangay Health Workers',
            'healthWorkers' => $workers,
            'residentAccounts' => $residentAccounts,
        ]);
    }

    public function create(): View
    {
        return view('pages.user-management.health-worker-create', [
            'active' => 'user-management',
            'pageTitle' => 'Create Account',
            'pageSubtitle' => 'Add a Barangay Health Worker account. A temporary password is generated and emailed to the worker.',
        ]);
    }

    /**
     * Slim Create Account — persists authentication account + role only.
     * Does not manufacture personal/employment profile demographics.
     */
    public function store(StoreHealthWorkerRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $temporaryPassword = null;
        $user = $this->accounts->createFromSlimForm($data, $temporaryPassword);

        // Sent after the account transaction has committed; a mail failure never undoes the account.
        // The generated password is emailed to the worker only and is never shown on screen.
        $sent = $this->accounts->sendCredentialsEmail($user, (string) $temporaryPassword);
        $address = strtolower(trim((string) $user->email));

        return redirect()
            ->route('user-management.index', ['tab' => 'workers'])
            ->with('status', $sent
                ? "Health Worker account created successfully. Login details were emailed to {$address}."
                : "Health Worker account created successfully, but the welcome email to {$address} could not be sent. Check the address, then use \"Send new temporary password\" on the account to try again.")
            ->with('mail_warning', ! $sent);
    }

    public function edit(string $id): View
    {
        $this->abortIfDeletedStaff($id);

        $worker = HealthWorkerUiCatalog::find($id);
        $mutableUser = HealthWorkerUiCatalog::findMutableUser($id);

        return view('pages.user-management.health-worker-edit', [
            'active' => 'user-management',
            'pageTitle' => 'Edit Account Details',
            'pageSubtitle' => "Update the selected health worker's profile and account information.",
            'workerId' => $id,
            'demoWorker' => $worker,
            'workerIsMutable' => $mutableUser !== null,
            'offlineParentUserId' => $mutableUser?->getKey(),
            'offlineFieldHash' => $mutableUser !== null ? OfflineFieldHasher::healthWorker($mutableUser) : null,
        ]);
    }

    public function update(UpdateHealthWorkerRequest $request, string $id): RedirectResponse
    {
        $user = HealthWorkerUiCatalog::findMutableUser($id);

        if ($user === null) {
            return redirect()
                ->route('user-management.health-workers.edit', ['id' => $id])
                ->withErrors([
                    'hw_email' => 'This account could not be updated. Persistable accounts use numeric user IDs.',
                ]);
        }

        $data = $request->validated();
        $updated = $this->accounts->update($user, $data);

        return redirect()
            ->route('user-management.health-workers.view', ['id' => (string) $updated->id])
            ->with('status', 'Health Worker information updated successfully.');
    }

    /**
     * Admin action: replace the worker's password with a new emailed temporary password.
     */
    public function sendTemporaryPassword(string $id): RedirectResponse
    {
        $actor = Auth::user();
        $target = HealthWorkerUiCatalog::findMutableUser($id);

        if (! $actor instanceof User || $target === null) {
            return redirect()
                ->route('user-management.index', ['tab' => 'workers'])
                ->withErrors([
                    'hw_password' => 'This account could not be found. Persistable accounts use numeric user IDs.',
                ]);
        }

        $sent = $this->accounts->issueTemporaryPassword($target, $actor);
        $address = strtolower(trim((string) $target->email));

        return redirect()
            ->route('user-management.health-workers.view', ['id' => (string) $target->getKey()])
            ->with('status', $sent
                ? "A new temporary password was emailed to {$address}. It expires in ".TemporaryPassword::expiryHours().' hours.'
                : "A new temporary password was saved, but the email to {$address} could not be sent. Check the address, then send a new temporary password again.")
            ->with('mail_warning', ! $sent);
    }

    public function show(string $id): View
    {
        $this->abortIfDeletedStaff($id);

        $worker = HealthWorkerUiCatalog::find($id);

        return view('pages.user-management.health-worker-view', [
            'active' => 'user-management',
            'pageTitle' => 'View Health Worker Information',
            'pageSubtitle' => "Review the selected health worker's personal, contact, address, employment, and account information.",
            'workerId' => $id,
            'demoWorker' => $worker,
        ]);
    }

    /**
     * Deactivate TARGET Health Worker login access.
     * Never hard-deletes the staff row. Never logs out or rotates CSRF for the ACTOR Admin.
     */
    public function deactivate(Request $request, string $id): RedirectResponse
    {
        $actorId = $this->currentActorSessionUserId();
        $target = HealthWorkerUiCatalog::findMutableUser($id);

        if ($target === null) {
            return redirect()
                ->route('user-management.index', ['tab' => 'workers'])
                ->withErrors([
                    'hw_status' => 'This account could not be deactivated. Persistable accounts use numeric user IDs.',
                ]);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', Rule::in(AccountDisableReason::forStaff())],
        ], [
            'reason.required' => 'Choose a reason.',
            'reason.in' => 'Choose a valid reason for deactivating this account.',
        ]);
        $reason = $data['reason'];

        $this->accounts->deactivateAccount($target, $reason, $this->accounts->actingAdminId());
        $this->assertActorSessionUnchanged($actorId);

        return redirect()
            ->route('user-management.index', ['tab' => 'workers'])
            ->with('status', $reason === AccountDisableReason::DECEASED
                ? 'Account has been marked as deceased and sign-in is disabled. Historical records were preserved.'
                : 'Account access has been deactivated. Historical records were preserved.');
    }

    /**
     * Activate TARGET Health Worker login access.
     * Never authenticates the target. Never logs out or rotates CSRF for the ACTOR Admin.
     */
    public function activate(string $id): RedirectResponse
    {
        $actorId = $this->currentActorSessionUserId();
        $target = HealthWorkerUiCatalog::findMutableUser($id);

        if ($target === null) {
            return redirect()
                ->route('user-management.index', ['tab' => 'workers'])
                ->withErrors([
                    'hw_status' => 'This account could not be activated. Persistable accounts use numeric user IDs.',
                ]);
        }

        $this->accounts->activateAccount($target);
        $this->assertActorSessionUnchanged($actorId);

        return redirect()
            ->route('user-management.index', ['tab' => 'workers'])
            ->with('status', 'Account access has been activated.');
    }

    /**
     * Soft-delete TARGET login/access. Never hard-deletes identity or history.
     */
    public function destroy(string $id): RedirectResponse
    {
        $actorId = $this->currentActorSessionUserId();
        $target = HealthWorkerUiCatalog::findMutableUser($id);

        if ($target === null) {
            $this->abortIfDeletedStaff($id);

            return redirect()
                ->route('user-management.index', ['tab' => 'workers'])
                ->withErrors([
                    'hw_status' => 'This account could not be deleted. Persistable accounts use numeric user IDs.',
                ]);
        }

        $this->accounts->deleteAccount($target);
        $this->assertActorSessionUnchanged($actorId);

        return redirect()
            ->route('user-management.index', ['tab' => 'workers'])
            ->with('status', 'Account has been deleted. Historical records were preserved.');
    }

    /**
     * ACTOR = session-authenticated Admin performing the User Management action.
     */
    private function currentActorSessionUserId(): int|string|null
    {
        $fromSession = session()->get(Auth::guard()->getName());
        if ($fromSession !== null && $fromSession !== '') {
            return $fromSession;
        }

        $actor = Auth::user();

        return $actor instanceof User ? $actor->getAuthIdentifier() : null;
    }

    /**
     * Ensure ACTOR session id is still the pre-captured Admin after TARGET mutation.
     * Does not Auth::login() / regenerate / invalidate — only rebinds if drift occurred.
     */
    private function assertActorSessionUnchanged(int|string|null $actorId): void
    {
        if ($actorId === null || $actorId === '') {
            return;
        }

        $sessionKey = Auth::guard()->getName();
        $currentId = session()->get($sessionKey) ?? Auth::id();

        if ((string) $currentId === (string) $actorId && Auth::check()) {
            return;
        }

        $fresh = User::query()->whereKey($actorId)->first();
        if (! $fresh instanceof User || ! $fresh->isActive()) {
            return;
        }

        Auth::setUser($fresh);
        session([$sessionKey => $fresh->getAuthIdentifier()]);
    }

    private function abortIfDeletedStaff(string $id): void
    {
        $id = trim($id);
        if (! ctype_digit($id) || ! UserManagementErdMode::staffHasDeletedAt()) {
            return;
        }

        $deleted = User::queryWithDeleted()
            ->whereKey((int) $id)
            ->whereNotNull('deleted_at')
            ->exists();

        if ($deleted) {
            abort(404, 'Health worker not found.');
        }
    }
}
