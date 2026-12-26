<?php

namespace App\Support\Demandes;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\ConflitElement;
use App\Actions\Pages\ElementHoraires;
use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\User;

/** Une demande d'horaires, prête pour le bloc « demande ». Même rôle que `SuiviRubrique` : chaque adresse vérifie les droits de nouveau. */
final readonly class SuiviHoraires
{
    private function __construct(public Demande $demande, public string $action, public bool $peutPreciser, public bool $peutRefuser, public ?ConflitElement $conflit) {}

    /** @param array{relecture: bool, decision: bool, publication: bool, desaccord?: bool, suffixe?: string, place?: ?Place} $droits */
    public static function pour(PageProposal $item, Campus $site, User $acteur, array $droits): self
    {
        $element = app(ElementHoraires::class);
        $conflit = in_array($item->status, PageProposal::EN_COURS, true) ? $element->conflit($item, $site) : null;
        $autre = $item->author_id !== $acteur->id;
        $suffixe = $droits['suffixe'] ?? '';
        $action = route('admin.relecture.agir', $item).$suffixe;
        $envoi = ['revision' => $item->revision];
        $suite = $conflit ? null : QuiAgit::horaires($item, $acteur, $droits);
        $principal = match ($suite?->geste) {
            'approuver' => new Geste('Accepter', $action, $envoi + ['geste' => 'approuver'], ensuite: Geste::RESTE_A_PUBLIER),
            'publier' => new Geste('Publier', route('admin.publication.publier', $item).$suffixe, $envoi,
                'Accepté, pas encore en ligne.'.($site->public_number ? '' : ' Cette première publication montrera aussi le nom et le site de l’école.'), 'publier-'.$item->id),
            default => null,
        };

        return new self(
            demande: new Demande(
                id: $item->id, titre: 'Horaires', etat: DesaccordOuvert::etatPourNtanova($item, ! empty($droits['desaccord'])), pastille: $item->pastille(),
                depuis: Demande::depuis('Reçue', $item->created_at, true), origine: 'Proposée par l’établissement',
                ecole: $suffixe === '' ? $site->institution->name : null, lieu: $suffixe === '' ? Demande::lieu($site) : null,
                comparaison: $element->comparer($item, $site), principal: $principal, attend: $suite?->attend,
                ecoleId: $site->institution_id, place: $droits['place'] ?? null,
            ),
            action: $action,
            peutPreciser: ! $conflit && $droits['relecture'] && $autre && in_array($item->status, ['envoyee', 'acceptee'], true),
            // Acceptée, elle se publie ou se précise, comme les autres demandes ; dépassée, elle se refuse encore.
            peutRefuser: $droits['relecture'] && $droits['decision'] && $autre && in_array($item->status, PageProposal::EN_COURS, true) && ($item->status !== 'acceptee' || $conflit !== null),
            conflit: $conflit,
        );
    }
}
