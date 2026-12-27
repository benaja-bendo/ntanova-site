<?php

namespace App\Models;

use App\Enums\PermissionInterne;
use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Models\Role as RoleAttribue;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property Carbon|null $dialogue_blocked_at
 * @property string|null $dialogue_blocked_reason
 * @property string|null $dialogue_blocked_by
 * @property Carbon|null $closed_at
 * @property Carbon|null $erased_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['backup_two_factor_secret', 'google_subject', 'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, HasUuids, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'dialogue_blocked_at' => 'datetime',
            'password' => 'hashed',
            'closed_at' => 'datetime',
            'erased_at' => 'datetime',
        ];
    }

    /**
     * Toujours relue en base par les Policies : aucun mandat n'est gardé en mémoire.
     *
     * @return HasMany<SchoolMembership, $this>
     */
    public function schoolMemberships(): HasMany
    {
        return $this->hasMany(SchoolMembership::class);
    }

    /** @return HasMany<SchoolOwnership, $this> */
    public function promotions(): HasMany
    {
        return $this->hasMany(SchoolOwnership::class);
    }

    public function estBloqueDialogue(): bool
    {
        return $this->dialogue_blocked_at !== null;
    }

    public function estRelais(): bool
    {
        return $this->roles()->where('guard_name', 'web')->where('name', Role::Relais->value)->exists();
    }

    public function authVersion(): string
    {
        return hash_hmac('sha256', implode('|', [$this->id, $this->getAuthPassword(), $this->two_factor_secret, $this->backup_two_factor_secret]), config('app.key'));
    }

    public function fermerAutresSessions(bool $toutes = false): void
    {
        if (config('espaces.hotes')) {
            DB::table('browser_connections')->where('user_id', $this->id)->whereNull('revoked_at')
                ->when(! $toutes && session('connexion.id'), fn ($query) => $query->where('id', '!=', session('connexion.id')))
                ->update(['revoked_at' => now()]);
        }
        if (config('session.driver') === 'database') {
            DB::table(config('session.table'))->where('user_id', $this->id)
                ->when(! $toutes, fn ($query) => $query->where('id', '!=', session()->getId()))->delete();
        }
        $this->forceFill(['remember_token' => null])->save();
    }

    /** Les attributions sont relues à chaque contrôle, sans réutiliser une relation déjà chargée. */
    public function peutEnInterne(string $geste): bool
    {
        $permission = PermissionInterne::tryFrom($geste);
        if (! $permission) {
            return false;
        }
        $admis = array_filter(Role::cases(), fn ($role) => in_array($permission, $role->permissions(), true));

        return $this->roles()->where('guard_name', 'web')->whereIn('name', array_column($admis, 'value'))
            ->where(function ($query) use ($geste): void {
                $query->whereIn('name', [Role::Administrateur->value, Role::Fondateur->value])
                    ->orWhereHas('permissions', fn ($droits) => $droits->where('name', 'interne.'.$geste)->where('guard_name', 'web'));
            })->exists();
    }

    /** Lire un message reçu, y répondre et le classer : ces deux rôles, et aucun autre. */
    public function traiteLesMessages(): bool
    {
        return $this->hasAnyRole([Role::Administrateur->value, Role::Fondateur->value]);
    }

    /** Les noms et les numéros privés des écoles et des relais : le seul endroit qui en décide. */
    public function voitContactsPrives(): bool
    {
        return $this->roles()->where('guard_name', 'web')->whereIn('name', [Role::Administrateur->value, Role::Fondateur->value])->exists();
    }

    /**
     * Tous les gestes permis, relus en une fois pour composer un menu : même règle que peutEnInterne().
     *
     * @return list<string>
     */
    public function gestesInternes(): array
    {
        $this->load(['roles' => fn ($query) => $query->where('guard_name', 'web'), 'roles.permissions' => fn ($query) => $query->where('guard_name', 'web')]);
        $permis = [];
        foreach ($this->roles as $attribue) {
            if (! $attribue instanceof RoleAttribue) {
                continue;
            }
            $role = Role::tryFrom($attribue->name);
            foreach ($role?->permissions() ?? [] as $permission) {
                if (in_array($role, [Role::Administrateur, Role::Fondateur], true) || $attribue->permissions->contains('name', 'interne.'.$permission->value)) {
                    $permis[] = $permission->value;
                }
            }
        }

        return array_values(array_intersect(array_column(PermissionInterne::cases(), 'value'), $permis));
    }
}
