<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Session d'intervention temporaire d'un administrateur dans l'espace d'une école.
 * L'administrateur agit toujours sous sa propre identité (jamais d'usurpation de compte).
 *
 * @property string $mode 'gestion' (sans garant officiel) | 'support' (avec garant officiel)
 * @property string $scope 'tout' | 'page_publique' | 'lecture'
 * @property string|null $reason
 * @property Carbon $started_at
 * @property Carbon $expires_at
 * @property Carbon|null $ended_at
 */
#[Fillable(['admin_user_id', 'institution_id', 'campus_id', 'mode', 'scope', 'reason', 'started_at', 'expires_at', 'ended_at'])]
class AdminIntervention extends Model
{
    use HasUuids;

    public const MODE_GESTION = 'gestion';

    public const MODE_SUPPORT = 'support';

    public const SCOPE_TOUT = 'tout';

    public const DUREE_MINUTES = 60;

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }

    /** @return BelongsTo<Institution, $this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class)->withTrashed();
    }

    /** @return BelongsTo<Campus, $this> */
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class)->withTrashed();
    }

    /** @param Builder<AdminIntervention> $query */
    #[Scope]
    protected function actives(Builder $query): void
    {
        $query->whereNull('ended_at')->where('expires_at', '>', now());
    }

    public function estActive(): bool
    {
        return $this->ended_at === null && $this->expires_at->isFuture();
    }

    public function estSupport(): bool
    {
        return $this->mode === self::MODE_SUPPORT;
    }

    public function estGestion(): bool
    {
        return $this->mode === self::MODE_GESTION;
    }

    public function minutesRestantes(): int
    {
        return max(1, (int) ceil(now()->diffInSeconds($this->expires_at, false) / 60));
    }

    public function titreBandeau(): string
    {
        return $this->estSupport() ? 'Mode support NTanova' : 'Intervention NTanova';
    }

    public function texteBandeau(): string
    {
        if ($this->estSupport()) {
            return 'École gérée par sa direction officielle : vous intervenez en support. Toutes vos modifications sont enregistrées au nom de NTanova.'
                .($this->reason ? ' Motif : « '.$this->reason.' ».' : '');
        }

        return 'Aucun responsable officiel pour l’instant : vous gérez cet espace et sa page publique en attendant la prise en main par l’école.';
    }
}
