<?php

namespace App\Actions\Pages;

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ChangerPublication
{
    public function handle(User $acteur, string $id, int $version, string $motif, bool $retirer): void
    {
        DB::transaction(function () use ($acteur, $id, $version, $motif, $retirer): void {
            $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($acteur->peutEnInterne('publier'), 403);
            $site = Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail($id);
            abort_unless($site->page_version === $version && $retirer === ($site->publication !== Publication::Retiree), 409);
            abort_if(blank($motif), 422);
            $site->publication = $retirer ? Publication::Retiree : Publication::Brouillon;
            $site->retired_at = $retirer ? now() : null;
            $archive = null;
            if ($retirer) {
                ProgramProposal::retirerSite($site);
                CampusSectionProposal::retirerSite($site);
                CampusPublicationProposal::retirerSite($site);
                foreach ([$site->programs(), $site->cycles(), $site->fees(), $site->media()] as $rubrique) {
                    $rubrique->whereNull('retired_at')->update(['retired_at' => now()]);
                }
                $effacer = ['public_phone' => null, 'public_phone_agreed_on' => null, 'signboard_phone' => null,
                    'curriculum_note' => null, 'statement_body' => null, 'statement_stated_on' => null, 'facts' => [],
                    'teaching_languages' => [], 'contact_deadlines' => [], 'posts' => [], 'openings' => [],
                    'admissions' => [], 'accreditations' => [], 'class_sizes' => [],
                    'show_class_sizes_public' => false, 'show_openings_public' => false,
                    'languages_source' => null, 'languages_declared_on' => null, 'shifts_source' => null, 'shifts_declared_on' => null,
                    'latitude' => null, 'longitude' => null, 'position_source' => null, 'located_at' => null, 'surveyed_at' => null, 'landmark' => null,
                ];
                $archive = encrypt($site->only([...array_keys($effacer), 'shifts']));
                $site->forceFill($effacer);
            }
            $site->shifts = [];
            $site->page_version++;
            $site->save();
            PageProposal::query()->where('campus_id', $id)->whereIn('status', [...PageProposal::OUVERTES, 'constatee'])
                ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);

            foreach (PublicationAgreement::query()->where('campus_id', $id)->whereNull('closed_at')->orderBy('id')->lockForUpdate()->get() as $accord) {
                $accord->clore($acteur, 'retire', 'La fiche a été retirée. Un nouvel accord est nécessaire.');
            }

            $action = $retirer ? 'retirer' : 'rouvrir';
            DB::table('publication_decisions')->insert([
                'campus_id' => $id, 'actor_id' => $acteur->id, 'action' => $action, 'reason' => encrypt($motif), 'private_snapshot' => $archive, 'version' => $site->page_version, 'created_at' => now(),
            ]);
            activity('page')->performedOn($site)->causedBy($acteur)->event($action)->withProperties(['version' => $site->page_version])->log('Visibilité de la fiche');
        });
    }
}
