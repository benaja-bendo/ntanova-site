<?php

namespace App\Support\Demandes;

use App\Actions\Formations\ComparerFormation;
use App\Actions\Formations\ElementFormation;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\ConflitElement;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use App\Support\Enseignement;
use Illuminate\Support\Str;

/** Une demande sur une formation, prête pour le bloc « demande ». Même rôle que `SuiviRubrique`. */
final readonly class SuiviFormation
{
    private function __construct(
        public Demande $demande,
        public string $action,
        public bool $ouverte,
        public bool $assistee,
        public bool $peutPreciser,
        public bool $peutRefuser,
        public bool $peutAnnuler,
        public ?ConflitElement $conflit,
    ) {}

    /** @param array{relecture?: bool, decision?: bool, publication?: bool, peutPublierFondateur?: bool, sansRepresentation?: bool, desaccord?: bool, ecoleConfirme?: bool, suffixe?: string, place?: ?Place} $droits */
    public static function pour(ProgramProposal $item, Campus $site, ?SchoolMembership $mandat, User $acteur, array $droits): self
    {
        $peut = fn (string $droit): bool => ! $mandat && ($droits[$droit] ?? false);
        $element = app(ElementFormation::class);
        $statut = $item->status;
        $auteur = $item->author_id === $acteur->id;
        $assistee = $item->assistee();
        $autre = ! $item->participe($acteur);
        $propose = $mandat ? (bool) $item->membership_id : $auteur && ! $item->membership_id;
        $enCours = in_array($statut, ProgramProposal::EN_COURS, true);
        $ouverte = $enCours || in_array($statut, ProgramProposal::EN_PREPARATION, true);
        $conflit = $ouverte ? $element->conflit($item) : null;
        // L'école répond dans son espace ; NTanova lit ici la même suite que dans sa liste.
        $suite = $mandat || $conflit ? null : QuiAgit::correction($item, $site, $acteur, $droits);
        $aTransmettre = QuiAgit::versEcole($item, $peut('ecoleConfirme'));
        // Demander une précision sur une demande dépassée ne mènerait nulle part : elle se refuse.
        $peutPreciser = ! $conflit && $peut('relecture') && $autre && ! $assistee && ! $aTransmettre && in_array($statut, ['envoyee', 'acceptee'], true);
        $peutRefuser = $peut('relecture') && $peut('decision') && $autre && ! $assistee && ($statut === 'envoyee' || ($conflit && $enCours));
        $suffixe = $droits['suffixe'] ?? '';
        $garder = fn (string $adresse): string => $mandat || $suffixe !== '' ? $adresse.$suffixe : Place::garder($adresse);
        $action = $garder(AdressesEcole::formationsAgir($site, $item, $mandat));
        $envoi = ['revision' => $item->revision];
        $agir = fn (string $libelle, string $geste, ?string $annonce = null): Geste => new Geste($libelle, $action, $envoi + ['geste' => $geste], $annonce);

        $principal = match (true) {
            $conflit !== null => null,
            $mandat && $statut === 'a_confirmer' => $auteur ? null : $agir('Confirmer', 'confirmer', SuiviRubrique::sansReponse($item)),
            $mandat && $statut === 'precision' => $propose ? $agir('Répondre et confirmer', 'repondre') : null,
            (bool) $mandat => null,
            default => match ($suite->geste) {
                'transmettre' => $agir('Envoyer à l’école', 'transmettre', 'Cette école a maintenant un compte : c’est elle qui confirme.'),
                'repondre' => $agir('Répondre et confirmer', 'repondre'),
                'contacter' => $agir('Enregistrer le contact effectué', 'contacter'),
                'recueillir' => $agir('Consigner la réponse', 'recueillir'),
                'completer' => new Geste('Préparer la modification avec cette réponse', route('admin.formations.completer', [$site, $item]), lien: true),
                'approuver' => new Geste('Accepter', $action, $envoi + ['geste' => 'approuver'], ensuite: in_array($item->operation, ['retirer', 'retirer_groupe'], true) ? Geste::RESTE_A_RETIRER : Geste::RESTE_A_PUBLIER),
                'publier' => new Geste('Publier', $garder(route('admin.formations.publier', [$site, $item])), $envoi,
                    ($statut === 'confirmee' ? 'Confirmé par l’école' : 'Accepté').', pas encore en ligne.', 'publier-'.$item->id),
                default => null,
            },
        };
        $intitule = ElementFormation::intitule($item);
        $provenance = $peut('relecture') ? $item->evidence['provenance'] ?? null : null;

        return new self(
            demande: new Demande(
                id: $item->id,
                titre: $mandat && $assistee ? 'Proposé par NTanova : '.Str::lcfirst($intitule) : $intitule,
                etat: ! empty($droits['desaccord']) && DesaccordOuvert::garde($item) ? MotsDEtat::mot('desaccord', (bool) $mandat) : $item->etat((bool) $mandat),
                pastille: $item->pastille(),
                depuis: Demande::depuis(SuiviRubrique::verbe($item, (bool) $mandat), $item->proposed_at ?? $item->created_at, $ouverte),
                reponse: $mandat ? null : $item->reponseDeEcole(),
                origine: match (true) {
                    $item->parEcole() => 'Proposée par l’établissement',
                    $item->founder_exception => 'Publiée par NTanova',
                    default => null,
                },
                // « À traiter » nomme déjà l'école au-dessus.
                ecole: $mandat || $suffixe !== '' ? null : $site->institution->name,
                lieu: $mandat || $suffixe !== '' ? null : Demande::lieu($site),
                detail: $item->formation?->title,
                prive: $provenance ? CampusPublicationProposal::ORIGINES[$provenance['source_origin']].', le '.Enseignement::date($provenance['source_date']).' · '.$provenance['source_reference'] : null,
                comparaison: $item->payload ? app(ComparerFormation::class)->handle($item, $site) : null,
                ouverte: $ouverte,
                principal: $principal,
                attend: $suite?->attend,
                ecoleId: $mandat ? null : $site->institution_id, place: $droits['place'] ?? null,
            ),
            action: $action, ouverte: $ouverte, assistee: $assistee, peutPreciser: $peutPreciser, peutRefuser: (bool) $peutRefuser,
            peutAnnuler: $ouverte && (! $mandat && $assistee ? $peut('relecture') && ($auteur || $peut('decision')) : $propose && ! $autre),
            conflit: $conflit,
        );
    }
}
