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
     * @return array{rubriques:array<string,array{edition:int,lignes:list<string>}>,confirmation:?string,empreinte:string}
     */
    public function presentation(Campus $site): array
    {
        $rubriques = [];
        foreach (PublicationAgreement::query()->affiches()->where('campus_id', $site->id)->orderBy('section')->get() as $item) {
            if ($lignes = $item->lignes()) {
                $rubriques[$item->section->value] = ['edition' => $item->edition, 'lignes' => $lignes];
            }
        }
        // Même si le contenu redevient identique, la direction doit confirmer la nouvelle édition.
        $publications = PublicationAgreement::query()->where('campus_id', $site->id)->whereNotNull('published_at')->count();
        $empreinte = hash('sha256', json_encode([$site->id, $site->institution_id, $site->institution->name, $site->label,
            $site->public_number, $site->page_version, $site->shifts, $rubriques, $publications], JSON_THROW_ON_ERROR));
        $confirmation = PageConfirmation::query()->where('campus_id', $site->id)->where('fingerprint', $empreinte)
            ->first()?->confirmed_at->timezone('Africa/Brazzaville')->translatedFormat('j F Y');

        return compact('rubriques', 'confirmation', 'empreinte');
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
