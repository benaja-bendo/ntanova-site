<?php

namespace App\Actions\Ecoles;

use App\Actions\Rubriques\ElementRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\User;
use App\Notifications\CorrectionAConfirmer;
use App\Notifications\RetraitSurLaPage;
use App\Notifications\ZoneCacheeSurPhoto;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;

final class PrevenirEcole
{
    public function __construct(private VerifierRepresentationSite $representation, private ElementRubrique $element) {}

    /** Un courriel par jour au plus et par personne : dix corrections préparées le même matin n'en envoient pas dix. */
    public function handle(CampusSectionProposal|ProgramProposal $demande): void
    {
        $site = Campus::query()->with('institution')->findOrFail($demande->campus_id);
        $dejaPrevenus = [];
        foreach ([CampusSectionProposal::class, ProgramProposal::class] as $modele) {
            $recentes = $modele::query()->where('campus_id', $site->id)->whereKeyNot($demande->getKey())
                ->where('confirmation_due_at', '>', now()->addDays($modele::JOURS_POUR_REPONDRE - 1))->get();
            foreach ($recentes as $autre) {
                $dejaPrevenus = [...$dejaPrevenus, ...$this->destinataires($site, $autre)->modelKeys()];
            }
        }

        Notification::send($this->destinataires($site, $demande)->except($dejaPrevenus), new CorrectionAConfirmer($site->id, $site->institution->name));
    }

    /** La page entière attend l'école : chaque version envoyée se dit, même le même jour, car la précédente ne vaut plus. @param Collection<int,User> $destinataires */
    public function pageEntiere(Campus $site, Collection $destinataires): void
    {
        Notification::send($destinataires, new CorrectionAConfirmer($site->id, $site->institution->name, page: true));
    }

    /** NTanova vient d'ôter une information sans attendre : l'école l'apprend tout de suite. */
    public function retrait(Campus $site, string $quoi, User $auteur, bool $commun = false): void
    {
        Notification::send($this->representation->quiConfirme($site, $commun, $auteur->id), new RetraitSurLaPage($site->institution->name, $quoi));
    }

    /** NTanova vient de cacher une zone sur une photo en ligne : l'école l'apprend, sans rien avoir à confirmer. */
    public function zoneCachee(Campus $site, string $photo, User $auteur, bool $commun = false): void
    {
        Notification::send($this->representation->quiConfirme($site, $commun, $auteur->id), new ZoneCacheeSurPhoto($site->institution->name, $photo));
    }

    /** @return Collection<int,User> */
    private function destinataires(Campus $site, CampusSectionProposal|ProgramProposal $demande): Collection
    {
        return $this->representation->quiConfirme($site, $demande instanceof CampusSectionProposal && $this->element->estCommun($demande), $demande->author_id);
    }
}
