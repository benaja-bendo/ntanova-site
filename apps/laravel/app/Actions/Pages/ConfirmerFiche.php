<?php

namespace App\Actions\Pages;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\PageConfirmation;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ConfirmerFiche
{
    /** La fiche ne reçoit que les valeurs destinées aux familles.
     * @return array{classesAccord:array<string,string>,rubriques:array<string,array{edition:int,lignes:list<string>,date:string}>,confirmation:?string,empreinte:string}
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
        // Même si le contenu redevient identique, la direction doit confirmer la nouvelle édition.
        $publications = PublicationAgreement::query()->where('campus_id', $site->id)->whereNotNull('published_at')->count();
        $empreinte = hash('sha256', json_encode([$site->id, $site->institution_id, $site->institution->name, $site->label,
            $site->public_number, $site->page_version, $site->shifts, $rubriques, $publications, RenseignementsPublics::contenu($site)], JSON_THROW_ON_ERROR));
        $confirmation = PageConfirmation::query()->where('campus_id', $site->id)->where('fingerprint', $empreinte)
            ->first()?->confirmed_at->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY');

        return compact('rubriques', 'confirmation', 'empreinte', 'classesAccord');
    }

    /**
     * L'affiche à imprimer n'existe que pour une page publiée et confirmée par la direction.
     * « a_confirmer » : il ne manque que la confirmation ; null : rien à proposer.
     */
    public function affiche(Campus $site): ?string
    {
        if (! Campus::query()->publiques()->whereKey($site->id)->exists()) {
            return null;
        }
        if ($this->presentation($site)['confirmation'] !== null) {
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
            abort_unless(hash_equals($this->presentation($site)['empreinte'], $preuve), 409);
            if (PageConfirmation::query()->where('campus_id', $site->id)->where('fingerprint', $preuve)->exists()) {
                return;
            }
            $temoin = new PageConfirmation;
            $temoin->forceFill(['campus_id' => $site->id, 'membership_id' => $mandat->id, 'fingerprint' => $preuve, 'confirmed_at' => now()])->save();
            activity('accords')->performedOn($temoin)->causedBy($acteur)->event('confirmer')->log('Fiche confirmée par la direction');
        }, 3);
    }
}
