<?php

namespace App\Models;

use App\Support\TemporaryPassword;
use App\Support\UserManagementErdMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;

class ResidentAccount extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\ResidentAccountFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'resident_id',
        'first_name',
        'middle_name',
        'last_name',
        'zone',
        'zone_purok',
        'email',
        'password',
        'must_change_password',
        'temp_password_issued_at',
        'temp_password_expires_at',
        'disabled_at',
        'disabled_reason',
        'disabled_by',
        'disabled_note',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    public function getKeyName(): string
    {
        return UserManagementErdMode::residentAccountKeyName();
    }

    public function getIdAttribute(): mixed
    {
        $key = $this->getKeyName();

        return $this->attributes[$key] ?? null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'temp_password_issued_at' => 'datetime',
            'temp_password_expires_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /** True when an admin or the system disabled this account (for example the owner is deceased). */
    public function isDisabled(): bool
    {
        return $this->getAttribute('disabled_at') !== null;
    }

    /**
     * Accounts that are not disabled. Safe on schemas that predate the disable columns.
     *
     * @param  Builder<ResidentAccount>  $query
     */
    public function scopeEnabled(Builder $query): void
    {
        if (Schema::hasColumn($this->getTable(), 'disabled_at')) {
            $query->whereNull($this->qualifyColumn('disabled_at'));
        }
    }

    /** True while the account still has to replace its emailed temporary password. */
    public function holdsTemporaryPassword(): bool
    {
        return (bool) $this->getAttribute('must_change_password');
    }

    public function temporaryPasswordExpired(): bool
    {
        if (! $this->holdsTemporaryPassword()) {
            return false;
        }

        $expiresAt = $this->getAttribute('temp_password_expires_at');

        return $expiresAt !== null && $expiresAt->isPast();
    }

    /** Store a new password that the resident must replace at first login. */
    public function issueTemporaryPassword(string $plain): void
    {
        $this->forceFill([
            'password' => $plain,
            'must_change_password' => true,
            'temp_password_issued_at' => now(),
            'temp_password_expires_at' => TemporaryPassword::expiresAt(),
        ]);
    }

    /** Clear the temporary-password markers (after the resident chose or reset a password). */
    public function clearTemporaryPassword(): void
    {
        $this->forceFill([
            'must_change_password' => false,
            'temp_password_issued_at' => null,
            'temp_password_expires_at' => null,
        ]);
    }

    public function getZoneAttribute(mixed $value): ?string
    {
        if ($value !== null && $value !== '') {
            return (string) $value;
        }

        if (Schema::hasColumn($this->getTable(), 'zone_purok')) {
            return (string) ($this->attributes['zone_purok'] ?? '');
        }

        return null;
    }

    public function setZoneAttribute(mixed $value): void
    {
        $zone = trim((string) $value);

        if (Schema::hasColumn($this->getTable(), 'zone')) {
            $this->attributes['zone'] = $zone;
        }

        if (Schema::hasColumn($this->getTable(), 'zone_purok')) {
            $this->attributes['zone_purok'] = $zone;
        }
    }

    public function getResidentIdAttribute(): mixed
    {
        if (! Schema::hasColumn($this->getTable(), 'resident_id')) {
            return null;
        }

        return $this->attributes['resident_id'] ?? null;
    }

    /**
     * Optional link to an official household-profiling resident (legacy / when column exists).
     *
     * @return BelongsTo<Resident, $this>
     */
    public function resident(): BelongsTo
    {
        $residentKey = (new Resident)->getKeyName();

        return $this->belongsTo(Resident::class, 'resident_id', $residentKey);
    }
}
