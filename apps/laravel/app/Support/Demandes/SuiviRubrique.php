<?php

namespace App\Support\Demandes;

use App\Actions\Pages\ConflitElement;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Rubriques\ComparerRubrique;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Enums\Publication;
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
    ) {}

    /** @param array{relecture?: bool, decision?: bool, publication?: bool, peutPublierFondateur?: bool, sansRepresentation?: bool, ecoleConfirme?: bool, depuisFile?: bool, suffixe?: string} $droits */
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
        // Préparée avant que l'école ait son compte : elle part chez elle au lieu d'être relue ici.
        $aTransmettre = ! $assistee && ! $item->membership_id && ! $item->urgent && $ouverte && $peut('ecoleConfirme');
        $deNtanova = ! $mandat && ! $item->membership_id && ! $conflit && in_array($item->section, PublierBrouillon::RUBRIQUES_ADMISSIBLES, true);
        // Sans compte d'école, personne d'autre ne relira : son auteur la publie.
        $aPublier = $deNtanova && $peut('peutPublierFondateur') && $peut('sansRepresentation') && $auteur && $statut === 'envoyee' && $site->publication === Publication::Publiee;
        $avecLaPage = $deNtanova && ! $retrait && in_array($statut, ['envoyee', 'acceptee'], true) && $site->publication === Publication::Brouillon;
        // Commun à plusieurs sites : la direction de l'établissement répond, pas celle d'un seul site.
        $peutRepondre = ! $mandat || ! $element->estCommun($item) || app(ProposerRubrique::class)->peutCommun($acteur, $site, $mandat);
        $photo = $item->section === 'photos' && ! $retrait ? $item->payload['apres'] : null;
        // Depuis « À traiter », chaque adresse sait où revenir.
        $suffixe = $droits['suffixe'] ?? '';
        $action = AdressesEcole::rubriqueAgir($site, $item, $mandat).$suffixe;
        $envoi = ['revision' => $item->revision];
        $agir = $envoi + ($peut('depuisFile') ? ['retour' => 'index'] : []);

        $principal = match (true) {
            $conflit !== null => null,
            $mandat && $statut === 'a_confirmer' => $auteur || ! $peutRepondre ? null
                : new Geste('Confirmer', $action, $envoi + ['geste' => 'confirmer'], self::sansReponse($item)),
            $mandat && $statut === 'precision' => new Geste('Répondre', $action, $envoi + ['geste' => 'repondre']),
            (bool) $mandat => null,
            $aTransmettre => $peut('relecture') && ($auteur || $peut('decision'))
                ? new Geste('Envoyer à l’école', $action, $agir + ['geste' => 'transmettre'], 'Cette école a maintenant un compte : c’est elle qui confirme.') : null,
            $statut === 'precision' => $peut('relecture') && ! $item->membership_id && $auteur ? new Geste('Répondre', $action, $agir + ['geste' => 'repondre']) : null,
            $statut === 'envoyee' && $peut('decision') && ! $participe => new Geste('Approuver', $action, $agir + ['geste' => 'approuver']),
            $aPublier => new Geste(match (true) {
                $retrait => 'Retirer de la page',
                $photo !== null => 'Publier cette photo',
                default => 'Publier cette correction',
            }, route('admin.rubriques.publier-fondateur', [$site, $item]).$suffixe, $envoi + ['demande' => $item->id]
                // L'origine de la photo, déjà donnée, dit pourquoi elle paraît.
                + ($photo ? ['motif' => 'Photo : '.($item->evidence['source'] ?? 'origine non notée')] : []), retrait: $retrait),
            // La page n'existe pas encore : une rubrique seule ne peut pas se publier.
            $avecLaPage => new Geste('Préparer la première publication', route('admin.catalogue.publier.voir', $site),
                annonce: ($photo ? 'Cette photo' : 'Ce changement').' paraîtra avec la première publication de la page.', lien: true),
            in_array($statut, ['acceptee', 'confirmee'], true) && $peut('publication') && $item->publiablePar($acteur) => new Geste('Publier sur la page publique', route('admin.rubriques.publier', [$site, $item]).$suffixe, $envoi,
                ($statut === 'confirmee' ? 'Confirmé par l’école' : 'Accepté').', pas encore en ligne.', 'publier-'.$item->id),
            default => null,
        };

        return new self(
            demande: new Demande(
                id: $item->id,
                titre: CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section,
                etat: match (true) {
                    $aPublier => MotsDEtat::mot($retrait ? 'retrait_a_confirmer' : 'acceptee', false),
                    $avecLaPage => MotsDEtat::mot('avec_la_page', false),
                    default => $item->etat((bool) $mandat),
                },
                pastille: $item->pastille(),
                depuis: Demande::depuis(self::verbe($item, (bool) $mandat), $item->created_at, $ouverte),
                reponse: $mandat ? null : $item->reponseDeEcole(),
                origine: $item->parEcole() ? 'Proposée par l’établissement' : null,
                ecole: $peut('depuisFile') ? $site->institution->name : null,
                lieu: $peut('depuisFile') ? implode(' · ', array_filter([$site->label, $site->public_number ? 'nº '.$site->public_number : null])) : null,
                detail: $ouverte ? $element->cible($item) : ContenuRubrique::detail($item),
                prive: $mandat ? null : self::prive($item),
                comparaison: app(ComparerRubrique::class)->handle($item, $site, $mandat),
                ouverte: $ouverte,
                urgence: $item->urgent ? 'Prioritaire · Retrait urgent' : null,
                principal: $principal,
            ),
            action: $action, ouverte: $ouverte, assistee: $assistee, retrait: $retrait,
            // Le message de conflit et les boutons lisent les mêmes droits : l'un n'annonce jamais un geste absent de l'autre.
            peutPreciser: $peut('relecture') && ! $participe && ! $assistee && ! $aTransmettre && in_array($statut, ['envoyee', 'acceptee'], true),
            peutRefuser: $peut('decision') && ! $participe && ! $assistee && ($statut === 'envoyee' || $conflit !== null),
            peutAnnuler: $mandat ? $participe && $ouverte : $peut('relecture') && $ouverte && ($assistee ? $auteur || $peut('decision') : ! $item->membership_id && $auteur),
            peutRepondre: $peutRepondre, aPublier: $aPublier, avecLaPage: $avecLaPage, aTransmettre: $aTransmettre,
            visiteSeule: $element->visiteSeule($item, $site), conflit: $conflit, photo: $photo,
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
