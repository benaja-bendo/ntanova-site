<?php

namespace App\Actions\Pages;

use App\Enums\NiveauPage;
use App\Models\PageConfirmation;
use App\Support\Enseignement;
use Illuminate\Support\Carbon;

/** Le niveau d'une page, ce qui le prouve, et celui qui resterait sans le oui de l'école. */
final readonly class NiveauAtteint
{
    public function __construct(
        public NiveauPage $niveau,
        public NiveauPage $sansOui,
        public ?PageConfirmation $oui,
        public ?Carbon $visite,
    ) {}

    public function tenue(): bool
    {
        return $this->niveau === NiveauPage::Tenue;
    }

    /** La date qui suit la pastille ; elle ne dit jamais qui a répondu, ni comment. */
    public function precision(): string
    {
        return match ($this->niveau) {
            NiveauPage::Tenue => 'page confirmée le '.Enseignement::date($this->oui?->confirmed_at),
            NiveauPage::Verifiee => 'l’école a dit oui à sa page le '.Enseignement::date($this->oui?->confirmed_at),
            NiveauPage::Vue => 'le '.Enseignement::date($this->visite),
            NiveauPage::Ajoutee, NiveauPage::Declaree => 'sans visite sur place',
        };
    }

    /** La visite garde sa ligne : un accord de l'école ne la remplace pas. */
    public function ligneDeVisite(): ?string
    {
        return $this->visite !== null && $this->niveau !== NiveauPage::Vue ? 'Vue sur place le '.Enseignement::date($this->visite).'.' : null;
    }
}
