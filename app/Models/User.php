<?php

namespace App\Models;

use App\Enums\StudioPermission;
use App\Enums\UserRole;
use BackedEnum;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use LogicException;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Traits\HasRoles;

/**
 * A person who can sign in to the studio. Roles come from
 * spatie/laravel-permission; a person holds at most one (UserRole). Change a
 * role or the disabled state only through App\Actions\People, which check
 * App\Policies\UserPolicy and the last-owner rule.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $pending_email
 * @property Carbon|null $pending_email_requested_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $disabled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, TrustedDevice> $trustedDevices
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'roles', 'permissions'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    use HasRoles {
        hasPermissionTo as protected roleHasPermissionTo;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'pending_email_requested_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /**
     * Nothing in the studio deletes a person (D-064), and the last owner can
     * never be removed (D-063); this stops code from doing it by accident.
     * Checked here rather than in a "deleting" listener, because HasRoles'
     * own listener detaches the roles first.
     */
    public function delete(): ?bool
    {
        $isOwner = $this->roles()->where('name', UserRole::Owner->value)->exists();

        if ($isOwner && User::query()->enabledOwners()->whereKeyNot($this->getKey())->doesntExist()) {
            throw new LogicException('The last owner cannot be removed.');
        }

        return parent::delete();
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Whether the person has a confirmed authenticator app (TOTP). An app
     * whose set-up was never finished with a correct code does not count.
     */
    public function hasAuthenticatorApp(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /**
     * Whether the person has a second factor: a confirmed authenticator app
     * or a passkey. Every studio account must (D-065; EnsureSecondFactor).
     */
    public function hasSecondFactor(): bool
    {
        return $this->hasAuthenticatorApp() || $this->passkeys()->exists();
    }

    /**
     * @return HasMany<TrustedDevice, $this>
     */
    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    /**
     * The person's studio role, or null if they hold none. Should a person
     * ever hold several, the most powerful one is returned.
     */
    public function studioRole(): ?UserRole
    {
        return $this->getRoleNames()
            ->map(fn (string $name) => UserRole::tryFrom($name))
            ->filter()
            ->sortByDesc(fn (UserRole $role) => $role->rank())
            ->first();
    }

    public function isOwner(): bool
    {
        return $this->studioRole() === UserRole::Owner;
    }

    /**
     * Whether the person may do this. Disabled people may do nothing.
     */
    public function holds(StudioPermission $permission): bool
    {
        return $this->checkPermissionTo($permission->value);
    }

    /**
     * Every permission check of spatie/laravel-permission ends here: its
     * Gate::before hook, PermissionMiddleware, can() and checkPermissionTo().
     * A disabled person holds nothing, whatever their role, so a check made
     * anywhere refuses them even if SignOutDisabledAccounts has not run.
     *
     * @param  string|int|BackedEnum|Permission  $permission
     */
    public function hasPermissionTo($permission, ?string $guardName = null): bool
    {
        return ! $this->isDisabled() && $this->roleHasPermissionTo($permission, $guardName);
    }

    /**
     * Enabled people who hold the owner role.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeEnabledOwners(Builder $query): Builder
    {
        return $query
            ->whereHas('roles', fn (Builder $roles) => $roles->where('name', UserRole::Owner->value))
            ->whereNull('disabled_at');
    }

    /**
     * A disabled account receives no password reset link. The response is
     * the same as for any other address, so it reveals nothing.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        if ($this->isDisabled()) {
            return;
        }

        parent::sendPasswordResetNotification($token);
    }
}
