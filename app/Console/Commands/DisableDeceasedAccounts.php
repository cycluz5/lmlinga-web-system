<?php

namespace App\Console\Commands;

use App\Models\DeathRequest;
use App\Models\Resident;
use App\Support\ResidentAccountDisabler;
use Illuminate\Console\Command;

final class DisableDeceasedAccounts extends Command
{
    protected $signature = 'accounts:disable-deceased {--apply : Actually disable the accounts (default is a dry run)}';

    protected $description = 'Disable chatbot accounts that belong to residents with an approved death record (dry run unless --apply).';

    public function handle(ResidentAccountDisabler $disabler): int
    {
        $residentIds = DeathRequest::query()
            ->approved()
            ->whereNotNull('resident_id')
            ->pluck('resident_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values();

        $residents = Resident::query()->whereIn((new Resident)->getKeyName(), $residentIds->all())->get();

        if (! $this->option('apply')) {
            $count = $residents
                ->sum(static fn (Resident $resident): int => $disabler->previewForDeceasedResident($resident)->count());

            $this->info("Dry run: {$count} account(s) would be disabled for {$residents->count()} deceased resident(s). Re-run with --apply to disable them.");

            return self::SUCCESS;
        }

        $disabled = $disabler->disableForDeceasedResidents($residents, null);

        $this->info(count($disabled).' account(s) disabled.');

        return self::SUCCESS;
    }
}
