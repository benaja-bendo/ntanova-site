<?php

namespace App\Support\Demandes;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\ConflitElement;
use App\Actions\Pages\RetourEnLigne;
use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Rubriques\ComparerRubrique;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use App\Support\Enseignement;

/**
 * Une demande de rubrique, prête pour le bloc « demande » : ce qu'elle dit, et ce que cette personne peut en faire.
 * Les droits lus ici ne servent qu'à montrer les bons boutons ; chaque adresse les vérifie de nouveau.
 */
final readonly class SuiviRubrique
{
    /** @param array<string, mixed>|null $photo */
    private function __construct(
        public Demande $demande,
        public string $action,
        public bool $ouverte,
        public bool $assistee,
        public bool $retrait,
        public bool $peutPreciser,
        public bool $peutRefuser,
        public bool $peutAnnuler,
        public bool $peutRepondre,
        public bool $aPublier,
        public bool $avecLaPage,
        public bool $aTransmettre,
        public bool $visiteSeule,
        public ?ConflitElement $conflit,
        public ?array $photo,
        public ?string $revient,
    ) {}

    /** @param array{relecture?: bool, decision?: bool, publication?: bool, peutPublierFondateur?: bool, sansRepresentation?: bool, aUnCompte?: bool, desaccord?: bool, ecoleConfirme?: bool, depuisFile?: bool, suffixe?: string, place?: ?Place, aReprendre?: bool, entier?: bool} $droits */
    public static function pour(CampusSectionProposal $item, Campus $site, ?SchoolMembership $mandat, User $acteur, array $droits): self
    {
        $peut = fn (string $droit): bool => ! $mandat && ($droits[$droit] ?? false);
        $element = app(ElementRubrique::class);
        $statut = $item->status;
        $participe = $item->participe($acteur);
        $auteur = $item->author_id === $acteur->id;
        $assistee = $item->assistee();
        $ouverte = in_array($statut, CampusSectionProposal::EN_COURS, true);
        $conflit = $ouverte ? $element->conflit($item, $site) : null;
        $retrait = $item->operation === 'retirer';
        // L'école répond dans son espace ; NTanova lit ici la même suite que dans sa liste.
        if ($item->section === 'mot_direction' && ! $mandat && $ouverte) {
            $droits['aUnCompte'] ??= app(VerifierRepresentationSite::class)->aUnCompte($site);
        }
        $suite = $mandat || $conflit ? null : QuiAgit::correction($item, $site, $acteur, $droits);
        $aTransmettre = QuiAgit::versEcole($item, $peut('ecoleConfirme'));
        $aPublier = $suite?->geste === 'publier_seul';
        $avecLaPage = $suite !== null && QuiAgit::avecLaPage($item, $site);
        // Commun à plusieurs sites : la direction de l'établissement répond, pas celle d'un seul site.
        $peutRepondre = ! $mandat || ! $element->estCommun($item) || app(ProposerRubrique::class)->peutCommun($acteur, $site, $mandat);
        $photo = $item->section === 'photos' && ! $retrait ? $item->payload['apres'] : null;
        // Depuis « À traiter », chaque adresse sait où revenir.
        $suffixe = $droits['suffixe'] ?? '';
        // Sur l'écran d'une rubrique, ouvert depuis un dossier, la place continue avec chaque geste.
        $garder = fn (string $adresse): string => $mandat || $suffixe !== '' ? $adresse.$suffixe : Place::garder($adresse);
        $action = $garder(AdressesEcole::rubriqueAgir($site, $item, $mandat));
        $envoi = ['revision' => $item->revision];
        $agir = $envoi + ($peut('depuisFile') ? ['retour' => 'index'] : []);

        $avecElle = ($photo ? 'Cette photo' : 'Ce changement').' paraîtra avec '.$site->miseEnLigne().' de la page.';

        $revient = $ouverte && $item->urgent ? app(RetourEnLigne::class)->quoi($item, $site) : null;

        // Pendant un désaccord, la demande attend ; un retrait urgent continue, mais ce qu'il cache ne revient pas.
        $garde = ! empty($droits['desaccord']) && DesaccordOuvert::garde($item);
        $resteCache = $revient !== null && ! empty($droits['desaccord']);

        $principal = match (true) {
            $conflit !== null => null,
            $mandat && $statut === 'a_confirmer' => $auteur || ! $peutRepondre ? null
                : new Geste('Confirmer', $action, $envoi + ['geste' => 'confirmer'], self::sansReponse($item)),
            $mandat && $statut === 'precision' => new Geste('Répondre', $action, $envoi + ['geste' => 'repondre']),
            (bool) $mandat => null,
            default => match ($suite->geste) {
                'transmettre' => new Geste('Envoyer à l’école', $action, $agir + ['geste' => 'transmettre'], 'Cette école a maintenant un compte : c’est elle qui confirme.'),
                'repondre' => new Geste('Répondre', $action, $agir + ['geste' => 'repondre']),
                'approuver' => new Geste('Accepter', $action, $agir + ['geste' => 'approuver'], ensuite: $retrait ? Geste::RESTE_A_RETIRER : Geste::RESTE_A_PUBLIER),
                'publier_seul' => new Geste($retrait ? 'Retirer de la page' : 'Publier', $garder(route('admin.rubriques.publier-fondateur', [$site, $item])), $envoi + ['demande' => $item->id]
                    // L'origine de la photo, déjà donnée, dit pourquoi elle paraît.
                    + ($photo ? ['motif' => 'Photo : '.($item->evidence['source'] ?? 'origine non notée')] : []), retrait: $retrait),
                'avec_la_page' => ($droits['aReprendre'] ?? false) ? null : new Geste('Préparer '.$site->miseEnLigne(), ($droits['place'] ?? null)?->sur(route('admin.catalogue.publier.voir', $site)) ?? Place::garder(route('admin.catalogue.publier.voir', $site)),
                    annonce: $avecElle, lien: true),
                'publier' => new Geste('Publier', $garder(route('admin.rubriques.publier', [$site, $item])), $envoi,
                    ($statut === 'confirmee' ? 'Confirmé par l’école' : 'Accepté').', pas encore en ligne.', 'publier-'.$item->id),
                default => null,
            },
        };

        return new self(
            demande: new Demande(
                id: $item->id,
                titre: CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section,
                etat: match (true) {
                    $garde => MotsDEtat::mot('desaccord', (bool) $mandat),
                    // Dans « À traiter », le mot du filtre où la demande est comptée.
                    $suffixe !== '' && $item->urgent && $statut === 'envoyee' => DemandesATraiter::ETATS['verifier'],
                    $aPublier => MotsDEtat::mot($retrait ? 'retrait_a_confirmer' : 'acceptee', false),
                    $avecLaPage => MotsDEtat::mot('avec_la_page', false),
                    default => $item->etat((bool) $mandat),
                },
                pastille: $item->pastille((bool) $mandat),
                depuis: Demande::depuis(self::verbe($item, (bool) $mandat), $item->created_at, $ouverte),
                reponse: $mandat ? null : $item->reponseDeEcole(),
                origine: $item->parEcole() ? 'Proposée par l’établissement' : null,
                ecole: $peut('depuisFile') ? $site->institution->name : null,
                lieu: $peut('depuisFile') ? Demande::lieu($site) : null,
                detail: $ouverte ? $element->cible($item) : ContenuRubrique::detail($item, $droits['entier'] ?? false),
                prive: $mandat ? null : self::prive($item),
                comparaison: app(ComparerRubrique::class)->handle($item, $site, $mandat),
                ouverte: $ouverte,
                urgence: $item->urgent ? 'Prioritaire · Retrait urgent' : null,
                principal: $principal,
                attend: $suite?->geste === 'avec_la_page' && $principal === null ? $avecElle.' La suite est plus bas, avec la réponse de l’école.' : $suite?->attend,
                ecoleId: $mandat ? null : $site->institution_id, place: $droits['place'] ?? null,
            ),
            action: $action, ouverte: $ouverte, assistee: $assistee, retrait: $retrait,
            // Le message de conflit et les boutons lisent les mêmes droits : l'un n'annonce jamais un geste absent de l'autre.
            peutPreciser: $conflit === null && $peut('relecture') && ! $participe && ! $assistee && ! $aTransmettre && in_array($statut, ['envoyee', 'acceptee'], true),
            peutRefuser: $peut('decision') && ! $participe && ! $assistee && ($statut === 'envoyee' || $conflit !== null) && ! $resteCache,
            peutAnnuler: $mandat ? $participe && $ouverte && ! $resteCache : $peut('relecture') && $ouverte && ($assistee ? $auteur || $peut('decision') : ! $item->membership_id && $auteur)
                // Annuler remettrait l'information en ligne : c'est à une autre personne de refuser.
                && $revient === null,
            peutRepondre: $peutRepondre, aPublier: $aPublier, avecLaPage: $avecLaPage, aTransmettre: $aTransmettre,
            visiteSeule: $element->visiteSeule($item, $site), conflit: $conflit, photo: $photo,
            revient: $revient,
        );
    }

    public static function verbe(CampusSectionProposal|ProgramProposal $item, bool $ecole): string
    {
        return match (true) {
            ! $item->parEcole() => 'Préparée par NTanova',
            $ecole => 'Envoyée',
            default => 'Reçue',
        };
    }

    public static function sansReponse(CampusSectionProposal|ProgramProposal $item): string
    {
        return 'Rien ne change sur la page sans votre accord. Répondez avant le '.Enseignement::date($item->confirmation_due_at).'. Sans réponse, la page reste comme elle est.';
    }

    private static function prive(CampusSectionProposal $item): ?string
    {
        $preuve = $item->evidence ?? [];

        return match (true) {
            isset($preuve['droit']) => (ContenuRubrique::DROITS_PHOTO[$preuve['droit']] ?? $preuve['droit']).' · '.$preuve['source'],
            $item->assistee() => $preuve['provenance']['source_label'] ?? $preuve['provenance']['source_reference'] ?? null,
            default => null,
        };
    }
}
