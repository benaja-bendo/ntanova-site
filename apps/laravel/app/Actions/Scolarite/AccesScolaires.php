<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicLink;
use App\Models\ArchiveGrant;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\ServicesScolaires;
use Illuminate\Support\Collection;

class AccesScolaires
{
    /** @return Collection<int,array<string,mixed>> */
    public function contextes(User $compte, ?string $ecole = null, bool $historique = false): Collection
    {
        $choix = collect();
        if (! ServicesScolaires::actif()) {
            return $choix;
        }
        foreach (['etudiant' => 'Étudiant', 'famille' => 'Suivi familial'] as $role => $nom) {
            if (! ServicesScolaires::actif($role)) {
                continue;
            }
            $liens = AcademicLink::query()->when($historique, fn ($q) => $q->where('user_id', $compte->id)->where('kind', $role)
                ->whereIn('status', AcademicLink::OUVERTS), fn ($q) => $q->courants($compte, $role))
                ->whereHas('campus', fn ($q) => $q->whereHas('institution')->when($ecole, fn ($q) => $q->where('institution_id', $ecole)))
                ->with(['campus', 'inscription.groupe', 'inscription.dossier'])->orderBy('id')->get();
            foreach ($liens as $lien) {
                $choix->push(['ecole' => $lien->campus->institution_id, 'nom' => $nom,
                    'detail' => $lien->campus->displayName().' · '.($role === 'famille' ? ($historique ? $lien->reference : $lien->inscription->dossier->alias).' · '.$lien->school_year : ($lien->inscription?->groupe->libelle() ?? $lien->school_year)),
                    'url' => $historique ? route($role === 'famille' ? 'famille.demandes' : 'scolarite.demandes') : route($role === 'famille' ? 'famille.enfant' : 'scolarite.etudiant', $lien)]);
            }
        }

        if (ServicesScolaires::actif('professeur')) {
            $cours = TeachingAssignment::query()->where('user_id', $compte->id)
                ->when($historique, fn ($q) => $q->whereNull('revoked_at')->where('ends_at', '>', now()), fn ($q) => $q->enCours())
                ->whereHas('groupe.campus', fn ($s) => $s->whereHas('institution')->when($ecole, fn ($q) => $q->where('institution_id', $ecole)))
                ->with('groupe.campus')->orderBy('id')->get();
            foreach ($cours as $coursActif) {
                $groupe = $coursActif->groupe;
                $choix->push(['ecole' => $groupe->campus->institution_id, 'nom' => 'Professeur',
                    'detail' => $groupe->campus->displayName().' · '.$coursActif->subject.' · '.$groupe->libelle(),
                    'url' => $historique ? route('enseignement.index') : route('enseignement.cours', $coursActif)]);
            }
        }

        if (ServicesScolaires::actif('archives')) {
            $anciennes = ArchiveGrant::query()->accessibles($compte)->whereHas('inscription', fn ($q) => $q->when($ecole, fn ($q) => $q->where('institution_id', $ecole)))->with('inscription')->get();
            foreach ($anciennes->groupBy('inscription.institution_id') as $id => $archives) {
                $choix->push(['ecole' => $id, 'nom' => 'Ancien étudiant', 'detail' => 'Mes archives', 'url' => route('archives.voir', $id)]);
            }
        }

        return $choix;
    }

    /**
     * Tout ce qu'un départ complet ferme, quel que soit l'état des essais : un accès que la pause masque est fermé aussi,
     * sinon il reparaîtrait à leur réactivation.
     *
     * @return Collection<int,AcademicLink|TeachingAssignment|ArchiveGrant>
     */
    public function aRetirer(User $compte, string $ecole): Collection
    {
        $liens = AcademicLink::query()->where('user_id', $compte->id)->whereIn('status', AcademicLink::OUVERTS)
            ->whereHas('campus', fn ($q) => $q->withTrashed()->where('institution_id', $ecole))
            ->orderBy('id')->lockForUpdate()->get();
        $cours = TeachingAssignment::query()->where('user_id', $compte->id)->whereNull('revoked_at')->where('ends_at', '>', now())
            ->whereHas('groupe.campus', fn ($q) => $q->withTrashed()->where('institution_id', $ecole))
            ->orderBy('id')->lockForUpdate()->get();

        $archives = ArchiveGrant::query()->where('user_id', $compte->id)->whereNull('revoked_at')->where('expires_at', '>', now())
            ->whereHas('inscription', fn ($q) => $q->where('institution_id', $ecole))->orderBy('id')->lockForUpdate()->get();

        return $liens->toBase()->concat($cours)->concat($archives);
    }

    /**
     * Ce que l'écran du départ peut détailler : un accès dont le service est en pause se ferme sans s'afficher.
     *
     * @param  Collection<int,AcademicLink|TeachingAssignment|ArchiveGrant>  $liens
     * @return Collection<int,AcademicLink|TeachingAssignment|ArchiveGrant>
     */
    public function visibles(Collection $liens): Collection
    {
        return $liens->filter(fn (AcademicLink|TeachingAssignment|ArchiveGrant $lien): bool => ServicesScolaires::actif(match (true) {
            $lien instanceof TeachingAssignment => 'professeur',
            $lien instanceof ArchiveGrant => 'archives',
            default => $lien->kind === 'famille' ? 'famille' : 'etudiant',
        }))->values();
    }

    /** Des accès restent ouverts, liés à un essai en pause : la liste ne doit pas dire qu'il n'y en a aucun. */
    public function enPause(User $compte): bool
    {
        $ouverts = AcademicLink::query()->where('user_id', $compte->id)->whereIn('status', AcademicLink::OUVERTS)->get()->toBase()
            ->concat(TeachingAssignment::query()->where('user_id', $compte->id)->whereNull('revoked_at')->where('ends_at', '>', now())->get())
            ->concat(ArchiveGrant::query()->where('user_id', $compte->id)->whereNull('revoked_at')->where('expires_at', '>', now())->get());

        return $ouverts->count() > $this->visibles($ouverts)->count();
    }

    /** @param Collection<int,mixed> $liens */
    public function fermer(User $compte, Collection $liens): void
    {
        foreach ($liens as $lien) {
            $lien->retirer($compte);
        }
    }
}
