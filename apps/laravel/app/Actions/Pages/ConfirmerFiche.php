<?php

namespace App\Actions\Pages;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\PageConfirmation;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ConfirmerFiche
{
    public function __construct(private NiveauDePage $niveaux, private EmpreinteDePage $empreintes) {}

    /** La fiche ne reçoit que les valeurs destinées aux familles.
     * @return array{classesAccord:array<string,string>,rubriques:array<string,array{edition:int,lignes:list<string>,date:string}>,niveau:NiveauAtteint}
     */
    public function presentation(Campus $site): array
    {
        // Une création Eloquent ne recharge pas les valeurs par défaut de PostgreSQL.
        if ($site->wasRecentlyCreated) {
            $site = Campus::query()->findOrFail($site->id);
        }
        $rubriques = [];
        $classesAccord = [];
        foreach (PublicationAgreement::query()->affiches()->where('campus_id', $site->id)->orderBy('section')->get() as $item) {
            if ($item->expire()) {
                continue;
            }
            if ($lignes = $item->lignes()) {
                foreach ($item->payload['tarifs'] ?? [] as $tarif) {
                    $label = $tarif['classe'] ?? '';
                    $code = strtolower(str_replace(' ', '', $label));
                    if ($tarif['cycle'] === 'primaire' && preg_match('/^(cp|ce|cm)[12]$/D', $code)) {
                        $classesAccord['primaire-'.$code] = $label;
                    }
                }
                $rubriques[$item->section->value] = ['edition' => $item->edition, 'lignes' => $lignes, 'date' => $item->agreed_at->timezone('Africa/Brazzaville')->toDateString()];
            }
        }

        return compact('rubriques', 'classesAccord') + ['niveau' => $this->niveaux->de($site)];
    }

    /** La version exacte que la direction relit : elle est liée au formulaire, une page changée entre-temps se relit. */
    public function empreinte(Campus $site): string
    {
        return $this->empreintes->pour([$site->id])[$site->id];
    }

    /**
     * L'affiche à imprimer n'existe que pour une page publiée et tenue par l'école.
     * « a_confirmer » : il ne manque que la confirmation ; null : rien à proposer.
     */
    public function affiche(Campus $site): ?string
    {
        if (! Campus::query()->publiques()->whereKey($site->id)->exists()) {
            return null;
        }
        if ($this->niveaux->de($site)->tenue()) {
            return 'prete';
        }

        return Campus::query()->ouvert()->whereKey($site->id)->exists() ? 'a_confirmer' : null;
    }

    public function handle(User $acteur, string $id, string $campus, string $preuve): void
    {
        DB::transaction(function () use ($acteur, $id, $campus, $preuve): void {
            $site = Campus::query()->ouvert()->publiques()->lockForUpdate()->findOrFail($campus);
            $mandat = SchoolMembership::query()->disponibles($acteur)->where('role', RoleEcole::Directeur)->covering($site)
                ->sharedLock()->findOrFail($id);
            abort_unless(hash_equals($this->empreinte($site), $preuve), 409);
            // Un oui noté au téléphone, ou celui d'une direction partie, n'empêche pas celle d'aujourd'hui de confirmer.
            if (PageConfirmation::query()->where('campus_id', $site->id)->where('membership_id', $mandat->id)->where('page_fingerprint', $preuve)->whereNull('closed_at')->exists()) {
                return;
            }
            // Le niveau « confirmée par la direction » paraît sur la page : il attend de savoir qui dirige.
            DesaccordOuvert::exiger($site, DesaccordOuvert::PAS_ENCORE);
            $temoin = new PageConfirmation;
            $temoin->forceFill(['campus_id' => $site->id, 'membership_id' => $mandat->id, 'fingerprint' => $preuve, 'page_fingerprint' => $preuve, 'confirmed_at' => now()])->save();
            activity('accords')->performedOn($temoin)->causedBy($acteur)->event('confirmer')->log('Fiche confirmée par la direction');
        }, 3);
    }
}
