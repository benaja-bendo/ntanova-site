<?php

namespace App\Actions\Relais;

use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\GovernanceCase;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Les pages en ligne à qui il manque une chose qu'on voit depuis la rue. Rien n'est confié à personne : le relais y passe s'il
 * est devant. La réponse ne dit que ce que la page publique laisse déjà voir, jamais pourquoi une école n'y est pas.
 */
final class EcolesPresDuRelais
{
    /** De quoi couvrir tout le pays aujourd'hui, sans jamais lire une liste sans fin. */
    private const MAXIMUM = 500;

    /** @return list<array<string,mixed>> */
    public function lire(User $relais): array
    {
        $sansPhoto = CampusMedia::query()->whereColumn('campus_id', 'campuses.id')->whereIn('kind', CampusMedia::EN_TETE);
        $ceLieu = fn (Builder $q): Builder => $q->whereNull('campus_id')->orWhereColumn('campus_id', 'campuses.id');

        return Campus::query()->publiques()->ouvert()
            ->with(['institution:id,name,kind', 'cycles' => fn ($q) => $q->actifs()])
            // Une photo retirée l'a été pour une raison : seule une école qui n'en a jamais eu en demande une.
            ->withExists(['media as a_eu_une_photo' => fn ($q) => $q->whereIn('kind', CampusMedia::EN_TETE)])
            ->where(fn (Builder $q): Builder => $q->whereNotExists($sansPhoto)
                ->orWhereRaw("coalesce(btrim(landmark), '') = ''")->orWhereNull('latitude')->orWhereNull('longitude'))
            // Une école qui a un compte tient sa page elle-même.
            ->whereNotExists(SchoolMembership::query()->nonEchus()->whereColumn('institution_id', 'campuses.institution_id')->where($ceLieu))
            ->whereNotExists(GovernanceCase::query()->whereNull('closed_at')->whereColumn('institution_id', 'campuses.institution_id')->where($ceLieu))
            ->whereKeyNot($this->dejaVues($relais))
            ->orderBy('public_number')->limit(self::MAXIMUM)->get()
            ->map(fn (Campus $site): array => [
                'id' => $site->id, 'nom' => $site->institution->name, 'etiquette' => $site->label,
                'ville' => $site->city, 'quartier' => $site->neighbourhood ?? $site->district,
                'typeEcole' => $site->institution->kind, 'niveaux' => $site->cycles->pluck('cycle')->all(),
                'repere' => $site->landmark,
                'position' => $site->latitude === null || $site->longitude === null ? null
                    : ['latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude],
                'manque' => array_keys(array_filter([
                    'photo' => ! $site->getAttribute('a_eu_une_photo'),
                    'repere' => blank($site->landmark),
                    'position' => $site->latitude === null || $site->longitude === null,
                ])),
            ])->values()->all();
    }

    /**
     * Ce relais y est déjà passé, et attend la réponse. L'école visée se lit dans la preuve, chiffrée en base.
     *
     * @return list<string>
     */
    private function dejaVues(User $relais): array
    {
        return SchoolReport::query()->where('origin', 'relais')->where('author_id', $relais->id)
            ->whereIn('status', ['soumis', 'precision', 'examen'])->latest()->limit(self::MAXIMUM)->get(['id', 'campus_id', 'evidence'])
            ->flatMap(fn (SchoolReport $releve): array => [$releve->campus_id, $releve->evidence['doublonDe'] ?? null])
            ->filter()->unique()->values()->all();
    }
}
