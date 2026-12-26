<?php

namespace App\Actions\Pages;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Rubriques\ElementRubrique;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\PageProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PublierHoraires
{
    public function __construct(private ElementHoraires $element, private ElementRubrique $rubriques, private NiveauDePage $niveaux, private AttribuerAdressePublique $adresses = new AttribuerAdressePublique) {}

    public function handle(User $acteur, string $id, int $revision): void
    {
        DB::transaction(function () use ($acteur, $id, $revision): void {
            $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($acteur->peutEnInterne('publier'), 403);
            $site = Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail(PageProposal::findOrFail($id)->campus_id);
            $proposition = PageProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_if($acteur->id === $proposition->author_id, 403);
            // Double appui : rien à refaire, même si autre chose a paru depuis.
            if (in_array($proposition->status, [...PageProposal::A_VERIFIER, 'constatee'], true) && $proposition->revision - 1 === $revision) {
                return;
            }
            if ($proposition->status !== 'acceptee' || ! $proposition->decided_by || ! $proposition->decided_at || $revision !== $proposition->revision) {
                ConflitElement::dejaTraitee($proposition->etat());
            }
            // Comme la relecture et les accords : rien de neuf ne part d'un espace suspendu, ni sur une fiche retirée.
            abort_unless($site->private_status === 'ouvert' && $site->publication !== Publication::Retiree, 409);
            DesaccordOuvert::exiger($site);
            $this->element->conflit($proposition, $site)?->bloquerPublication();

            // Les horaires viennent toujours de l'école : son oui à la page les suit.
            $ouis = $this->niveaux->retenir($site);
            $this->adresses->handle($site);
            PageProposal::remplacerEnLigne($site);
            if ($site->publication === Publication::Brouillon) {
                // La fiche paraît par ses horaires : la première publication préparée n'a plus d'objet.
                CampusPublicationProposal::query()->where('campus_id', $site->id)->ouvertes()
                    ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);
            }
            $site->shifts_source = 'ecole';
            $site->shifts_declared_on = $proposition->created_at?->timezone('Africa/Brazzaville')->toDateString();
            $site->shifts = PageProposal::normaliser($proposition->shifts);
            $site->page_version++;
            $site->publication = Publication::Publiee;
            $site->save();
            $this->niveaux->prolonger($ouis, $proposition->membership_id);
            // NTanova écrit aussi les horaires avec les cycles et les langues.
            $this->rubriques->reviserEnLigne($site, 'enseignement');

            $proposition->status = 'diffusee';
            $proposition->revision++;
            $proposition->save();
            $proposition->tracer($acteur, 'publier');
        }, 3);
    }
}
