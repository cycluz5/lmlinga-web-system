<?php

namespace App\Support;

use App\Models\DeathRequest;
use App\Models\Resident;
use App\Models\ResidentAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Disables / restores resident chatbot accounts (resident_accounts).
 *
 * Deceased residents are matched to accounts in two ways:
 *  1. PRIMARY: resident_accounts.resident_id equals the resident's id.
 *  2. SECONDARY (only accounts whose resident_id is NULL): same first + last name (case-insensitive,
 *     trimmed, accents ignored) AND the same zone number as the resident's household.
 *
 * Logs carry ids and the reason only, never names or emails.
 */
final class ResidentAccountDisabler
{
    public const NOTE_MATCHED_BY_NAME_ZONE = 'matched by name and zone';

    /**
     * Disable every chatbot account that belongs to a deceased resident.
     *
     * Never throws: any failure is logged (ids only) and an empty list is returned.
     *
     * @return list<int|string> ids of the accounts disabled by this call
     */
    public function disableForDeceasedResident(Resident|int $resident, ?int $actorId): array
    {
        return $this->disableForDeceasedResidents([$resident], $actorId);
    }

    /**
     * Bulk form of {@see disableForDeceasedResident()}.
     *
     * @param  iterable<Resident|int>  $residents
     * @return list<int|string>
     */
    public function disableForDeceasedResidents(iterable $residents, ?int $actorId): array
    {
        $disabled = [];

        try {
            if (! $this->supportsDisable()) {
                return [];
            }

            $unlinkedPool = null;

            foreach ($residents as $candidate) {
                try {
                    $resident = $candidate instanceof Resident ? $candidate : Resident::query()->find($candidate);
                    if (! $resident instanceof Resident) {
                        continue;
                    }

                    foreach ($this->linkedAccounts($resident) as $account) {
                        if ($this->disable($account, AccountDisableReason::DECEASED, $actorId)) {
                            $disabled[] = $account->getKey();
                        }
                    }

                    $unlinkedPool ??= $this->unlinkedEnabledAccounts();

                    foreach ($this->nameZoneMatches($resident, $unlinkedPool) as $account) {
                        if ($this->disable($account, AccountDisableReason::DECEASED, $actorId, self::NOTE_MATCHED_BY_NAME_ZONE)) {
                            $disabled[] = $account->getKey();
                            $unlinkedPool = $unlinkedPool->reject(
                                static fn (ResidentAccount $a): bool => (string) $a->getKey() === (string) $account->getKey()
                            );
                        }
                    }
                } catch (Throwable $e) {
                    Log::warning('account.disable_failed', [
                        'resident_id' => $candidate instanceof Resident ? $candidate->getKey() : $candidate,
                        'exception' => $e::class,
                    ]);
                }
            }
        } catch (Throwable $e) {
            Log::warning('account.disable_failed', ['exception' => $e::class]);

            return $disabled;
        }

        return $disabled;
    }

    /**
     * Accounts that disableForDeceasedResident() would disable right now (nothing is changed).
     *
     * @return Collection<int, ResidentAccount>
     */
    public function previewForDeceasedResident(Resident $resident): Collection
    {
        if (! $this->supportsDisable()) {
            return collect();
        }

        return $this->linkedAccounts($resident)
            ->merge($this->nameZoneMatches($resident, $this->unlinkedEnabledAccounts()))
            ->values();
    }

    /**
     * @return bool true when the account was disabled now, false when it already was
     */
    public function disable(ResidentAccount $account, string $reason, ?int $actorId, ?string $note = null): bool
    {
        if ($account->isDisabled()) {
            return false;
        }

        $account->forceFill([
            'disabled_at' => now(),
            'disabled_reason' => $reason,
            'disabled_by' => $actorId,
            'disabled_note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null,
        ])->save();

        Log::info('account.disabled', [
            'account_id' => $account->getKey(),
            'reason' => $reason,
            'actor_id' => $actorId,
        ]);

        return true;
    }

    /**
     * @throws AccountRestoreRefused when the account is linked to a resident with an approved death record
     */
    public function restore(ResidentAccount $account, ?int $actorId): void
    {
        if (! $account->isDisabled()) {
            return;
        }

        $residentId = (int) ($account->resident_id ?? 0);
        if ($residentId > 0 && DeathRequest::approvedForResident($residentId) !== null) {
            throw new AccountRestoreRefused('This resident has an approved death record, so the account cannot be restored.');
        }

        $account->forceFill([
            'disabled_at' => null,
            'disabled_reason' => null,
            'disabled_by' => null,
            'disabled_note' => null,
        ])->save();

        Log::info('account.restored', [
            'account_id' => $account->getKey(),
            'actor_id' => $actorId,
        ]);
    }

    private function supportsDisable(): bool
    {
        $table = (new ResidentAccount)->getTable();

        return Schema::hasTable($table) && Schema::hasColumn($table, 'disabled_at');
    }

    /**
     * @return Collection<int, ResidentAccount>
     */
    private function linkedAccounts(Resident $resident): Collection
    {
        if (! UserManagementErdMode::residentAccountsHaveResidentLink()) {
            return collect();
        }

        return ResidentAccount::query()
            ->where('resident_id', $resident->getKey())
            ->whereNull('disabled_at')
            ->get();
    }

    /**
     * @return Collection<int, ResidentAccount>
     */
    private function unlinkedEnabledAccounts(): Collection
    {
        $query = ResidentAccount::query()->whereNull('disabled_at');

        if (UserManagementErdMode::residentAccountsHaveResidentLink()) {
            $query->whereNull('resident_id');
        }

        return $query->get();
    }

    /**
     * @param  Collection<int, ResidentAccount>  $pool
     * @return Collection<int, ResidentAccount>
     */
    private function nameZoneMatches(Resident $resident, Collection $pool): Collection
    {
        if ($pool->isEmpty()) {
            return collect();
        }

        $first = self::normalizeName((string) $resident->first_name);
        $last = self::normalizeName((string) $resident->last_name);
        if ($first === '' || $last === '') {
            return collect();
        }

        $household = $resident->household()->first();
        $zone = $household !== null
            ? HouseholdZoneResolver::zoneNumberFromStoredValue(HouseholdZoneResolver::storedValueFromHousehold($household))
            : null;
        if ($zone === null) {
            return collect();
        }

        return $pool->filter(static function (ResidentAccount $account) use ($first, $last, $zone): bool {
            return self::normalizeName((string) $account->first_name) === $first
                && self::normalizeName((string) $account->last_name) === $last
                && HouseholdZoneResolver::zoneNumberFromStoredValue((string) $account->zone) === $zone;
        })->values();
    }

    private static function normalizeName(string $value): string
    {
        return Str::lower(Str::ascii(trim(preg_replace('/\s+/u', ' ', $value) ?? $value)));
    }
}
