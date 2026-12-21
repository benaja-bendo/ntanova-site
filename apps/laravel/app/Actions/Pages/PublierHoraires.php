<?php

namespace App\Actions\Pages;

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PublierHoraires
{
    public function handle(User $acteur, string $id, int $revision): void
    {
        DB::transaction(function () use ($acteur, $id, $revision): void {
            $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($acteur->peutEnInterne('publier'), 403);
            $site = Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail(PageProposal::findOrFail($id)->campus_id);
            $proposition = PageProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_if($acteur->id === $proposition->author_id, 403);
            abort_if($site->publication === Publication::Retiree, 409);
            if (in_array($proposition->status, ['diffusee', 'constatee', 'echec'], true)
                && $proposition->base_version + 1 === $site->page_version && $proposition->revision - 1 === $revision
                && $site->shifts === $proposition->shifts && $site->publication === Publication::Publiee) {
                return;
            }
            // Comme la relecture et les accords : rien de neuf ne part d'un espace suspendu.
            abort_unless($site->private_status === 'ouvert', 409);
            abort_unless($proposition->status === 'acceptee' && $proposition->decided_by && $proposition->decided_at
                && $proposition->base_version === $site->page_version && $revision === $proposition->revision, 409);

            if (! $site->public_number) {
                // Une ancienne fiche doit retrouver son adresse de la source.
                abort_unless($site->publication === Publication::Brouillon, 409);
                DB::statement('lock table campus_public_numbers in share row exclusive mode');
                do {
                    $numero = random_int(100000, 999999);
                } while (DB::table('campus_public_numbers')->where('number', $numero)->exists());
                $site->public_number = $numero;
                $site->public_slug = Str::slug($site->institution->name.' '.$site->label) ?: 'ecole';
            }
            PageProposal::query()->where('campus_id', $site->id)->where('status', 'constatee')
                ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);
            $site->shifts_source = 'ecole';
            $site->shifts_declared_on = $proposition->created_at?->timezone('Africa/Brazzaville')->toDateString();
            $site->shifts = PageProposal::normaliser($proposition->shifts);
            $site->page_version++;
            $site->publication = Publication::Publiee;
            $site->save();

            $proposition->status = 'diffusee';
            $proposition->revision++;
            $proposition->save();
            $proposition->tracer($acteur, 'publier');
        });
    }
}
