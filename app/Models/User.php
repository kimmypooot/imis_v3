<?php

namespace App\Models;

use App\Enums\OfficeDesignation;
use App\Enums\RoleName;
use App\Enums\RoleStatus;
use App\Enums\UserStatus;
use App\Support\Activities\OfficePermissions;
use App\Support\HR\OfficeHeads;
use App\Support\SystemAccess\TrainsRoleFollowsOffice;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use NotificationChannels\WebPush\HasPushSubscriptions;

/**
 * @property array<string, array<string, bool>>|null $notification_preferences
 */
#[Fillable([
    'name', 'honorific', 'first_name', 'middle_name', 'last_name', 'name_extension', 'sex', 'birthday', 'position', 'organizational_unit_id',
    'office_designation', 'username', 'email', 'password', 'status',
])]
#[Hidden(['password', 'remember_token', 'signature_path'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPushSubscriptions, Notifiable, PasskeyAuthenticatable;

    /**
     * The permissions that come with the account's office, remembered for the
     * office they were looked up for ({@see permissions()}).
     *
     * @var array{office: int|null, permissions: Collection<int, Permission>}|null
     */
    private ?array $officePermissions = null;

    /**
     * What the phone's passkey prompt shows under the name: the IMIS username
     * (people sign in by username, and the email may be shared or absent).
     */
    public function getPasskeyUsername(): string
    {
        return $this->username ?: (string) $this->getAuthIdentifier();
    }

    /**
     * Titles shown in front of a name (honorific), never part of it.
     * "Ma." is not here: it's short for Maria, a real given name.
     */
    public const HONORIFICS = ['Atty.', 'Dr.', 'Dra.', 'Engr.', 'Arch.', 'Hon.', 'Prof.'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'office_designation' => OfficeDesignation::class,
            'birthday' => 'date',
            'last_login_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'notification_preferences' => 'array',
            'previous_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'must_change_password' => 'boolean',
        ];
    }

    /**
     * Keeps the stored display name in step with the name parts, in the
     * legacy format: "First M. Last" (middle initial with a period), plus
     * the name extension when there is one ("First M. Last Jr.") and the
     * honorific in front ("Atty. First M. Last").
     */
    protected static function booted(): void
    {
        static::saved(fn () => app(OfficeHeads::class)->forget());

        static::saving(function (User $user) {
            if ($user->first_name !== null && $user->isDirty(['honorific', 'first_name', 'middle_name', 'last_name', 'name_extension'])) {
                $user->name = self::composeName($user->first_name, $user->middle_name, $user->last_name, $user->name_extension, $user->honorific);
            }

            // Division Chief / Field Director belongs to the office: moving
            // (e.g. a reassignment) ends it unless it's set again with the move.
            if ($user->exists && $user->isDirty('organizational_unit_id') && ! $user->isDirty('office_designation')) {
                $user->office_designation = null;
            }

            // Account lifecycle: a reactivated account counts as active from now.
            if ($user->exists && $user->isDirty('status')) {
                $user->status_changed_at = now();
            }

            // Password expiry counts from here (System Settings → Security).
            if ($user->isDirty('password')) {
                $user->password_changed_at = now();

                // Choosing a password of their own clears a Super
                // Administrator's override; the override sets both at once.
                if (! $user->isDirty('must_change_password')) {
                    $user->must_change_password = false;
                }
            }
        });

        // TRAINS scopes people by office, so their role there moves with them.
        static::updated(function (User $user) {
            if ($user->wasChanged('organizational_unit_id')) {
                app(TrainsRoleFollowsOffice::class)->moved($user, $user->getOriginal('organizational_unit_id'));
            }
        });

        // Keep the replaced hash so it can't be chosen again
        // (password_policy_history). Only the newest MAX are kept.
        static::updated(function (User $user) {
            $previous = $user->getOriginal('password');

            if (! $user->wasChanged('password') || blank($previous)) {
                return;
            }

            $user->passwordHistories()->create(['password' => $previous]);

            $keep = $user->passwordHistories()->latest('id')->limit(PasswordHistory::MAX)->pluck('id');
            $user->passwordHistories()->whereNotIn('id', $keep)->delete();
        });
    }

    /** @return HasMany<PasswordHistory, $this> */
    public function passwordHistories(): HasMany
    {
        return $this->hasMany(PasswordHistory::class);
    }

    public static function composeName(?string $first, ?string $middle, ?string $last, ?string $extension = null, ?string $honorific = null): string
    {
        $initial = filled($middle) ? mb_strtoupper(mb_substr(trim($middle), 0, 1)).'.' : null;

        return collect([trim((string) $honorific), trim((string) $first), $initial, trim((string) $last), trim((string) $extension)])->filter()->implode(' ');
    }

    /**
     * Separates a title typed in front of a first name ("Atty. Juan",
     * "ATTY. Juan") into the honorific, in its standard spelling, and the
     * first name. The period is required: "Hon" or "Arch" without one
     * could be a given name. A first name without a title comes back
     * unchanged.
     *
     * @return array{0: ?string, 1: string}
     */
    public static function splitHonorific(string $firstName): array
    {
        $firstName = trim($firstName);

        foreach (self::HONORIFICS as $honorific) {
            $pattern = '/^'.preg_quote($honorific, '/').'\s*(?=\S)/iu';

            if (preg_match($pattern, $firstName, $match)) {
                return [$honorific, trim(substr($firstName, strlen($match[0])))];
            }
        }

        return [null, $firstName];
    }

    /**
     * How greetings and the sign-in/out screens address the person: the
     * honorific and the whole first name ("Atty. Juan Pedro"). Null for an
     * account without a split name.
     */
    public function greetingName(): ?string
    {
        return filled($this->first_name) ? trim("{$this->honorific} {$this->first_name}") : null;
    }

    /**
     * The legacy systems have no honorific field and show the first name
     * as the person's name, so the title rides along there as before.
     */
    public function legacyFirstName(): ?string
    {
        return $this->first_name === null ? null : trim("{$this->honorific} {$this->first_name}");
    }

    /**
     * The office (Regional Support Unit / field office) the user belongs
     * to — the legacy `fo_rsu`.
     *
     * @return BelongsTo<OrganizationalUnit, $this>
     */
    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class);
    }

    /**
     * HR-1: this person's employee record, if HR has set one up.
     *
     * @return HasOne<Employee, $this>
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /**
     * Feedback, suggestions and recommendations this user sent.
     *
     * @return HasMany<Feedback, $this>
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }

    /**
     * Surname first, for lists sorted by surname: "Dela Cruz, Juan T. Jr."
     * Falls back to the display name when the name parts aren't set.
     *
     * @return Attribute<string, never>
     */
    protected function listName(): Attribute
    {
        return Attribute::get(function (): string {
            if (blank($this->last_name)) {
                return $this->name;
            }

            $given = self::composeName($this->first_name, $this->middle_name, null, $this->name_extension);

            return collect([trim($this->last_name), $given])->filter()->implode(', ');
        });
    }

    /**
     * Public URL of the profile photo, or null for the default avatar.
     *
     * @return Attribute<string|null, never>
     */
    protected function profilePhotoUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->profile_photo_path
            ? Storage::disk('public')->url($this->profile_photo_path)
            : null);
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * Shifts the current sign-in time to "previous", so the account menu
     * can show when the user last signed in before this session.
     */
    public function recordLogin(): void
    {
        $this->forceFill([
            'previous_login_at' => $this->last_login_at,
            'last_login_at' => now(),
        ])->saveQuietly();
    }

    /**
     * The roles assigned to this user, active or not — what the assignment
     * screens show. Authorization reads activeRoles().
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /**
     * The assigned roles that are active: the only ones that grant
     * anything. Deactivating a role (Roles & Permissions) takes its
     * permissions away from everyone holding it, without unassigning it.
     * The Super Administrator role can't be deactivated (UpdateRoleRequest).
     *
     * @return BelongsToMany<Role, $this>
     */
    public function activeRoles(): BelongsToMany
    {
        return $this->roles()->where('roles.status', RoleStatus::Active->value);
    }

    /**
     * This user's per-system access grants (one role per system).
     *
     * @return HasMany<ApplicationAccess, $this>
     */
    public function applicationAccess(): HasMany
    {
        return $this->hasMany(ApplicationAccess::class);
    }

    /**
     * All permissions granted to this user through its active roles.
     *
     * @return Collection<int, Permission>
     */
    /**
     * The permissions of the account's active roles, plus those that come
     * with its office ({@see OfficePermissions}: PALD curates the Calendar of
     * Activities). The office part is looked up once per office the account
     * is in, so a move to another office takes effect at once.
     */
    public function permissions(): Collection
    {
        $office = $this->organizational_unit_id;

        if ($this->officePermissions === null || $this->officePermissions['office'] !== $office) {
            $this->officePermissions = ['office' => $office, 'permissions' => OfficePermissions::for($this)];
        }

        return $this->loadMissing('activeRoles.permissions')
            ->activeRoles
            ->flatMap(fn (Role $role) => $role->permissions)
            ->merge($this->officePermissions['permissions'])
            ->unique('id')
            ->values();
    }

    public function hasRole(RoleName|string $role): bool
    {
        $role = $role instanceof RoleName ? $role->value : $role;

        return $this->loadMissing('activeRoles')->activeRoles->contains('name', $role);
    }

    /**
     * @param  array<int, RoleName|string>  $roles
     */
    public function hasAnyRole(array $roles): bool
    {
        return collect($roles)->contains(fn (RoleName|string $role) => $this->hasRole($role));
    }

    /**
     * @param  array<int, RoleName|string>  $roles
     */
    public function hasAllRoles(array $roles): bool
    {
        return collect($roles)->every(fn (RoleName|string $role) => $this->hasRole($role));
    }

    public function hasPermission(string $permission): bool
    {
        return $this->hasRole(RoleName::SuperAdmin) || $this->permissions()->contains('name', $permission);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        return collect($permissions)->contains(fn (string $permission) => $this->hasPermission($permission));
    }

    /**
     * @param  array<int, string>  $permissions
     */
    public function hasAllPermissions(array $permissions): bool
    {
        return collect($permissions)->every(fn (string $permission) => $this->hasPermission($permission));
    }
}
