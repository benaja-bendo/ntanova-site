<?php

namespace App\Actions\Ecoles;

use App\Actions\Relais\GererPaieRelais;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExaminerSignalement
{
    /** @param array<string,mixed> $champs */
    public function handle(User $acteur, string $id, array $champs, bool $interne): SchoolReport
    {
        try {
            return DB::transaction(function () use ($acteur, $id, $champs, $interne): SchoolReport {
                $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
                $item = SchoolReport::query()->lockForUpdate()->findOrFail($id);
                $geste = $champs['geste'];
                if ($interne) {
                    abort_unless($acteur->peutEnInterne('decider'), 403);
                    abort_if($item->author_id === $acteur->id && $item->origin !== 'administration', 403);
                } else {
                    abort_unless($item->author_id === $acteur->id, 404);
                    abort_if($item->origin === 'relais' && ! $acteur->estRelais(), 403);
                }
                abort_unless(in_array($item->status, ['soumis', 'precision', 'examen'], true) && $item->revision === (int) $champs['revision'], 409);

                $suivant = match (true) {
                    ! $interne && $geste === 'retirer' => 'retire',
                    ! $interne && $geste === 'repondre' && $item->status === 'precision' => 'soumis',
                    $interne && $geste === 'preciser' => 'precision',
                    $interne && $geste === 'refuser' => 'refuse',
                    $interne && $geste === 'examen' => 'examen',
                    $interne && in_array($geste, ['creer', 'ajouter', 'rattacher'], true) => 'rattache',
                    default => abort(409),
                };
                $item->status = $suivant;
                if ($suivant === 'rattache') {
                    $item->campus_id = $this->identifier($champs)->id;
                    if ($item->origin === 'relais' && ($item->evidence['type'] ?? null) !== 'correction' && ! empty($champs['crediter_relais'])) {
                        $montant = isset($champs['montant_relais']) && (int) $champs['montant_relais'] > 0 ? (int) $champs['montant_relais'] : 500;
                        app(GererPaieRelais::class)->enregistrerGainInterne(
                            $acteur,
                            $item->author_id,
                            'releve',
                            $item->id,
                            $montant,
                            now('Africa/Brazzaville')->toDateString(),
                            'Relevé accepté : '.$item->school_name,
                        );
                    }
                }
                $item->dialogue = [...$item->dialogue, ['action' => $geste, 'texte' => $champs['message'] ?? '', 'le' => now()->toIso8601String()]];
                $item->revision++;
                $item->save();
                activity('ecoles')->causedBy($acteur)->performedOn($item)->event($geste)
                    ->withProperties(['revision' => $item->revision, 'site' => $item->campus_id])->log('Examen du signalement');

                return $item;
            });
        } catch (UniqueConstraintViolationException $erreur) {
            if (! str_contains($erreur->getMessage(), 'campuses_registration_key_unique')) {
                throw $erreur;
            }
            throw ValidationException::withMessages(['site' => 'Un site identique vient d’être créé. Comparez les fiches avant tout rattachement.']);
        }
    }

    /** @param array<string,mixed> $champs */
    private function identifier(array $champs): Campus
    {
        if (! ($champs['compare'] ?? false)) {
            throw ValidationException::withMessages(['compare' => 'Comparez les sites avant de décider.']);
        }
        if ($champs['geste'] === 'rattacher') {
            return Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail($champs['site']);
        }

        $ecole = $champs['geste'] === 'ajouter' ? Institution::query()->lockForUpdate()->findOrFail($champs['ecole'])
            : Institution::create(['name' => $champs['nom'], 'kind' => $champs['type']]);
        if (($ecole->memberships()->whereNull('campus_id')->whereNull('revoked_at')->exists()
            || $ecole->titres()->whereNull('campus_id')->whereNull('revoked_at')->exists()) && ! ($champs['portee'] ?? false)) {
            throw ValidationException::withMessages(['portee' => 'Vérifiez les droits existants sur tout l’établissement avant l’ajout.']);
        }
        $site = new Campus;
        $site->institution_id = $ecole->id;
        $site->label = $champs['libelle'] ?? null;
        $site->city = $champs['ville'];
        $site->district = $champs['quartier'] ?? null;
        $cle = array_map(fn (?string $v): string => Str::slug($v ?? ''), [$ecole->name, $site->city, $site->district, $site->label]);
        $site->registration_key = hash('sha256', implode('|', $cle));
        $site->save();

        return $site;
    }
}
