<?php

namespace App\Support\Demandes;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\PublierBrouillon;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\User;

/**
 * La suite d'une demande qui attend NTanova : le geste que cette personne peut faire, ou la phrase qui dit qui doit agir.
 * La liste et la demande ouverte lisent la même réponse. Rien n'est décidé ici : chaque adresse vérifie les droits de nouveau.
 */
final readonly class QuiAgit
{
    public const DECIDER = 'Une autre personne doit décider.';

    public const PUBLIER = 'Une autre personne doit publier.';

    private const TRANSMETTRE = 'Une autre personne doit l’envoyer à l’école.';

    private const CONTINUER = 'La personne qui a préparé cette question doit continuer.';

    private const REPONDRE = 'La personne qui a écrit cette correction doit répondre.';

    private const REFAIRE = 'Une autre personne doit décider. Tu peux aussi annuler cette démarche, puis refaire la modification et la publier toi-même.';

    private const PAGE = 'Rien à publier pour l’instant : la page de l’école n’est pas encore en ligne.';

    private const FONDATEUR = 'Le fondateur doit le publier.';

    private function __construct(public ?string $geste, public ?string $attend = null) {}

    /**
     * @param  list<string>  $gestes
     * @return array{relecture: bool, decision: bool, publication: bool, peutPublierFondateur: bool}
     */
    public static function droits(array $gestes): array
    {
        return [
            'relecture' => in_array('relire', $gestes, true), 'decision' => in_array('decider', $gestes, true),
            'publication' => in_array('publier', $gestes, true), 'peutPublierFondateur' => in_array('publier_sans_compte', $gestes, true),
        ];
    }

    /** @param array<string, mixed> $droits Ceux de `droits()`, et ce que `VerifierRepresentationSite::parSite()` dit de l'école. */
    public static function correction(CampusSectionProposal|ProgramProposal $item, Campus $site, User $acteur, array $droits): self
    {
        $peut = fn (string $droit): bool => (bool) ($droits[$droit] ?? false);
        $auteur = $item->author_id === $acteur->id;
        $enLigne = $site->publication === Publication::Publiee;
        if ($item instanceof CampusSectionProposal && $item->section === 'mot_direction' && $item->operation === 'enregistrer' && ! $item->membership_id && ! ($droits['aUnCompte'] ?? true)) {
            return new self(null, VerifierRepresentationSite::MOT_EN_ATTENTE);
        }
        if ($attend = self::desaccord($item, $droits)) {
            return $attend;
        }
        if (self::versEcole($item, $peut('ecoleConfirme'))) {
            return self::si($peut('relecture') && ($auteur || $peut('decision')), 'transmettre', self::TRANSMETTRE);
        }
        if (! $item->membership_id && isset(self::ETAPES[$item->status])) {
            [$geste, $sinon] = self::ETAPES[$item->status];

            return self::si($peut('relecture') && $auteur, $geste, $sinon);
        }
        $rubrique = $item instanceof CampusSectionProposal;
        if ($item->status === 'envoyee') {
            // Sans compte d'école, personne d'autre ne relira : son auteur la publie.
            $seul = $auteur && $enLigne && ! $item->membership_id && $peut('peutPublierFondateur') && $peut('sansRepresentation');

            return match (true) {
                $peut('relecture') && $peut('decision') && ! $item->participe($acteur) => new self('approuver'),
                $seul && $rubrique && self::admissible($item) => new self('publier_seul'),
                // Le vrai motif, à la place d'un geste que l'écran suivant refuserait.
                $auteur && ! $item->membership_id && ! empty($droits['blocage']) => new self(null, $droits['blocage']),
                $rubrique && $peut('relecture') && self::avecLaPage($item, $site) => new self('avec_la_page'),
                $seul && ! $rubrique => new self(null, self::REFAIRE),
                default => new self(null, self::DECIDER),
            };
        }
        if (! in_array($item->status, ['acceptee', 'confirmee'], true)) {
            return new self(null);
        }
        if ($enLigne) {
            return self::si($peut('publication') && $item->publiablePar($acteur), 'publier', self::PUBLIER);
        }

        return self::si($rubrique && $peut('relecture') && self::avecLaPage($item, $site), 'avec_la_page', self::PAGE);
    }

    /** Pendant un désaccord, ni accepter ni publier : la raison prend la place du bouton. @param array<string, mixed> $droits */
    private static function desaccord(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement|CampusPublicationProposal $item, array $droits): ?self
    {
        return ! empty($droits['desaccord']) && DesaccordOuvert::garde($item) ? new self(null, DesaccordOuvert::MOTIF) : null;
    }

    /** Ce que NTanova a commencé et que son auteur doit poursuivre. */
    private const ETAPES = [
        'preparee' => ['contacter', self::CONTINUER], 'contactee' => ['recueillir', self::CONTINUER], 'recue' => ['completer', self::CONTINUER],
        'precision' => ['repondre', self::REPONDRE],
    ];

    /** Préparée avant que l'école ait son compte : elle part chez elle au lieu d'être relue ici. */
    public static function versEcole(CampusSectionProposal|ProgramProposal $item, bool $ecoleConfirme): bool
    {
        return $ecoleConfirme && ! $item->assistee() && ! $item->membership_id && in_array($item->status, $item::EN_COURS, true)
            && ! ($item instanceof CampusSectionProposal && $item->urgent);
    }

    /** La page n'existe pas encore : une rubrique seule ne peut pas se publier. */
    public static function avecLaPage(CampusSectionProposal $item, Campus $site): bool
    {
        return $site->publication === Publication::Brouillon && ! $item->membership_id && $item->operation !== 'retirer'
            && self::admissible($item) && in_array($item->status, ['envoyee', 'acceptee'], true);
    }

    private static function admissible(CampusSectionProposal $item): bool
    {
        return in_array($item->section, PublierBrouillon::RUBRIQUES_ADMISSIBLES, true);
    }

    /** @param array<string, mixed> $droits */
    public static function horaires(PageProposal $item, User $acteur, array $droits): self
    {
        $autre = $item->author_id !== $acteur->id;

        return self::desaccord($item, $droits) ?? match ($item->status) {
            'envoyee' => self::si($autre && $droits['decision'], 'approuver', self::DECIDER),
            'acceptee' => self::si($autre && $droits['publication'], 'publier', self::PUBLIER),
            default => new self(null),
        };
    }

    /** @param array<string, mixed> $droits */
    public static function accord(PublicationAgreement $item, User $acteur, array $droits): self
    {
        $autre = $item->author_id !== $acteur->id;

        return self::desaccord($item, $droits) ?? match (true) {
            // Un numéro retiré, noté par cette personne : l'écran de l'accord s'ouvre, la publication attend quelqu'un.
            ! empty($droits['aDeux']) => new self('ouvrir'),
            // Noté par NTanova : le fondateur le publie, ou une autre personne une fois que l'école a confirmé.
            $item->note() => match (true) {
                $droits['publication'] && ($droits['peutPublierFondateur'] || ($item->confirmed_at !== null && $autre)) => new self('ouvrir'),
                default => new self(null, $item->confirmed_at === null ? self::FONDATEUR : self::PUBLIER),
            },
            $item->status === 'soumis' => self::si($autre && $droits['decision'], 'verifier', self::DECIDER),
            $item->status === 'verifie' => self::si($autre && $droits['publication'], 'publier', self::PUBLIER),
            default => new self(null),
        };
    }

    /** Les gestes qui mettent une page entière en ligne : une deuxième personne, le fondateur sans école, le fondateur après l'école. */
    public const PUBLIENT = ['publier', 'publier_seul', 'publier_apres_ecole'];

    /**
     * Une page entière avant sa mise en ligne. L'écran, la liste et l'action lisent cette règle, et elle seule.
     *
     * @param  array<string, mixed>  $droits  Ceux de `droits()`, de `VerifierRepresentationSite::parSite()`, et `depassee` : la page a changé, ou le oui de l'école ne vaut plus.
     */
    public static function premiere(CampusPublicationProposal $item, User $acteur, array $droits): self
    {
        $peut = fn (string $droit): bool => (bool) ($droits[$droit] ?? false);
        if ($attend = self::desaccord($item, $droits)) {
            return $attend;
        }
        // Une page retirée à la demande de sa direction ne revient pas par une seule personne.
        $sansEcole = $peut('sansRepresentation') && ! $item->assistee() && ! $peut('aDeux');
        if ($peut('depassee') || ($item->assistee() && $peut('sansRepresentation'))) {
            return self::si($peut('relecture'), 'preparer', 'Une autre personne doit préparer la page de nouveau : elle a changé.');
        }
        if ($peut('decision') && $peut('publication') && ! $item->participe($acteur)) {
            return new self('publier');
        }
        if ($sansEcole && $peut('peutPublierFondateur')) {
            return new self('publier_seul');
        }
        $manque = self::pourquoiPasPublier($item, $acteur, $droits);

        return match (true) {
            ! empty($droits['blocage']) => new self(null, $droits['blocage']),
            $item->status === 'confirmee' => self::si($peut('peutPublierFondateur') && $peut('ecoleConfirmePage'), 'publier_apres_ecole', $manque),
            $item->status === 'a_confirmer' => new self(null, 'L’école lit cette page : rien à faire avant sa réponse.'),
            $peut('ecoleConfirmePage') => self::si($peut('relecture') && ($item->author_id === $acteur->id || $peut('decision')), 'envoyer', 'La personne qui a préparé cette page doit l’envoyer à l’école.'),
            default => new self(null, $manque),
        };
    }

    /** Ce qui manque à cette personne pour publier la page, jamais « une autre personne » sans dire laquelle. @param array<string, mixed> $droits */
    public static function pourquoiPasPublier(CampusPublicationProposal $item, User $acteur, array $droits): string
    {
        if (! $droits['publication'] || ! $droits['decision']) {
            return 'Il te manque le droit de publier : le fondateur ou un administrateur doit le faire.';
        }
        $part = $item->author_id === $acteur->id ? 'Tu as préparé cette page' : 'Tu as écrit une partie de cette page';

        return $part.match (true) {
            (bool) ($droits['aDeux'] ?? false) && ! ($droits['ecoleConfirmePage'] ?? false) => '. Elle a été retirée à la demande de la direction : une autre personne doit la relire et la publier.',
            $item->status === 'confirmee' => '. L’école l’a confirmée : le fondateur, ou une personne qui peut publier et n’a rien écrit ici, doit la publier.',
            (bool) ($droits['ecoleConfirmePage'] ?? false) => '. Sans attendre l’école, une personne qui peut publier, et qui n’a rien écrit ici, peut la mettre en ligne.',
            default => '. Une personne qui peut publier, et qui n’a rien écrit ici, doit la relire.',
        };
    }

    private static function si(bool $peut, string $geste, string $sinon): self
    {
        return $peut ? new self($geste) : new self(null, $sinon);
    }
}
