<?php

namespace App\Actions\Ecoles;

use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** L'origine dépend du parcours authentifié. Le terminal ne choisit ni l'auteur ni une autorité. */
class RecevoirSignalement
{
    /** @param array<string,mixed> $champs */
    public function formulaire(User $auteur, array $champs, bool $interne = false): SchoolReport
    {
        $origine = $interne ? 'administration' : $champs['source'];
        abort_unless($interne || in_array($origine, ['particulier', 'direction'], true), 403);

        return $this->enregistrer($auteur, $champs, $origine, ['precision' => $champs['precision'] ?? null]);
    }

    /** Corps de ReleveAEnvoyer dans apps/relais. Le propriétaire du brouillon est contrôlé à l'envoi.
     * @param  array<string,mixed>  $releve
     */
    public function terrain(User $acteur, string $proprietaire, array $releve): SchoolReport
    {
        abort_unless($proprietaire === $acteur->id, 403);
        $champs = Validator::make($releve, [
            'id' => 'required|uuid', 'type' => 'required|in:releve,correction,contre_visite', 'prisLe' => 'required|date',
            'nomEnseigne' => 'required|string|max:200', 'typeEcole' => ['required', Rule::in(array_keys(SchoolReport::TYPES))],
            'niveaux' => 'present|array|max:8', 'niveaux.*' => 'distinct|in:creche,maternelle,primaire,college,lycee,technique,superieur,autre_formation',
            'repere' => 'nullable|string|max:500', 'doublonDe' => 'nullable|uuid', 'autreSiteDe' => 'nullable|uuid',
            'corrigeReleveId' => 'required_if:type,correction|nullable|uuid', 'lotId' => 'nullable|uuid',
            'reponseDoublon' => 'nullable|in:la_meme,une_autre,autre_site,autre_ecole,ne_sait_pas',
            'position' => 'nullable|array:latitude,longitude', 'position.latitude' => 'required_with:position|numeric|between:-90,90',
            'position.longitude' => 'required_with:position|numeric|between:-180,180', 'precisionM' => 'nullable|numeric|min:0',
            'remarque' => 'nullable|string|max:500', 'sigle' => 'nullable|string|max:120',
            'programme' => 'nullable|string|max:500', 'programmesVus' => 'nullable|string|max:1000', 'programmesEnPhoto' => 'boolean',
            'formationsVues' => 'array|max:100', 'numeroEnseigne' => 'nullable|string|max:40', 'direction' => 'nullable|string|max:40',
            'repasser' => 'nullable|string|max:200', 'vusSurPlace' => 'array|max:100', 'cloture' => 'nullable|string|max:40',
        ], [
            'position.latitude.between' => 'La latitude est hors limites. Reprenez la position de l’école.',
            'position.longitude.between' => 'La longitude est hors limites. Reprenez la position de l’école.',
        ])->validate();

        return $this->enregistrer($acteur, ['nom' => $champs['nomEnseigne'], 'type' => $champs['typeEcole'], 'envoi' => $champs['id']], 'relais', $champs);
    }

    /** L'ordre des champs JSON ne change pas la preuve. Celui des listes est significatif.
     * @param  array<array-key,mixed>  $donnees
     */
    private function canonique(array $donnees): string
    {
        if (! array_is_list($donnees)) {
            ksort($donnees);
        }
        foreach ($donnees as $cle => $valeur) {
            if (is_array($valeur)) {
                $donnees[$cle] = ['objet' => $this->canonique($valeur)];
            }
        }

        return json_encode($donnees, JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $champs
     * @param  array<string,mixed>  $preuve
     */
    private function enregistrer(User $auteur, array $champs, string $origine, array $preuve): SchoolReport
    {
        return DB::transaction(function () use ($auteur, $champs, $origine, $preuve): SchoolReport {
            $auteur = User::query()->sharedLock()->findOrFail($auteur->id);
            abort_unless($auteur->hasVerifiedEmail(), 403);
            abort_if($origine === 'administration' && ! $auteur->peutEnInterne('decider'), 403);
            abort_if($origine === 'relais' && ! $auteur->estRelais(), 403);
            DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [strtolower($champs['envoi'])]);
            $precedent = SchoolReport::query()->where('request_id', $champs['envoi'])->first();
            if ($precedent) {
                abort_unless($precedent->author_id === $auteur->id && $precedent->origin === $origine
                    && $precedent->school_name === $champs['nom'] && $precedent->city === ($champs['ville'] ?? null)
                    && $precedent->district === ($champs['quartier'] ?? null) && $precedent->kind === $champs['type']
                    // La base rend 18 là où le téléphone a envoyé 18.0 : on compare les deux sous leur forme enregistrée.
                    && $this->canonique($precedent->evidence) === $this->canonique($preuve),
                    $origine === 'relais' ? 409 : 422, 'La référence a déjà été utilisée pour un envoi différent.');

                return $precedent;
            }
            $item = new SchoolReport;
            $item->request_id = $champs['envoi'];
            $item->author_id = $auteur->id;
            $item->origin = $origine;
            $item->school_name = $champs['nom'];
            $item->city = $champs['ville'] ?? null;
            $item->district = $champs['quartier'] ?? null;
            $item->kind = $champs['type'];
            $item->evidence = $preuve;
            $item->dialogue = [];
            $item->save();
            activity('ecoles')->causedBy($auteur)->performedOn($item)->event('signalement')->withProperties(['origine' => $origine])->log('Signalement reçu');

            return $item;
        });
    }
}
