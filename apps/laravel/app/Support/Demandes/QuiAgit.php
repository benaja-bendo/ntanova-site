<?php

namespace App\Support\Demandes;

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

        return match ($item->status) {
            'envoyee' => self::si($autre && $droits['decision'], 'approuver', self::DECIDER),
            'acceptee' => self::si($autre && $droits['publication'], 'publier', self::PUBLIER),
            default => new self(null),
        };
    }

    /** @param array<string, mixed> $droits */
    public static function accord(PublicationAgreement $item, User $acteur, array $droits): self
    {
        $autre = $item->author_id !== $acteur->id;

        return match (true) {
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

    /** La première publication se relit et se décide sur son écran, d'un seul geste. Son auteur ne la publie que si personne ne représente l'école. @param array<string, mixed> $droits */
    public static function premiere(CampusPublicationProposal $item, User $acteur, array $droits): self
    {
        $peut = $item->author_id === $acteur->id ? $droits['peutPublierFondateur'] && ($droits['sansRepresentation'] ?? false) : $droits['decision'] && $droits['publication'];

        return self::si($droits['relecture'] && $peut, 'relire', $droits['decision'] && $item->author_id !== $acteur->id ? self::PUBLIER : self::DECIDER);
    }

    private static function si(bool $peut, string $geste, string $sinon): self
    {
        return $peut ? new self($geste) : new self(null, $sinon);
    }
}
