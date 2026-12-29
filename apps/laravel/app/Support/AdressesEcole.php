<?php

namespace App\Support;

use App\Enums\RubriquePublique;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;

/**
 * Centralise la génération des adresses lisibles de l'espace école
 * (mono-hôte `/mon-ecole/{numero}/...` et sous-domaine `ecole.ntanova.com/{numero}/...`),
 * avec repli transparent sur les routes UUID pour les sites brouillons sans numéro public.
 */
final class AdressesEcole
{
    public static function prefixe(): string
    {
        return config('espaces.hotes.ecole') ? '' : '/mon-ecole';
    }

    /**
     * Site de référence (numéro public 6 chiffres) pour construire les adresses lisibles d'un mandat.
     * Pour un directeur d'établissement (campus_id nul), suit le numéro de la requête courante
     * s'il appartient à l'établissement, sinon le premier site publié par numéro public croissant.
     */
    public static function siteReference(SchoolMembership $mandat, ?Campus $contexte = null): ?Campus
    {
        if ($contexte && $contexte->public_number) {
            return $contexte;
        }

        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return $site;
        }

        if ($mandat->campus_id !== null) {
            return null;
        }

        $numeroRoute = request()->route('numero');
        if (is_string($numeroRoute) && preg_match('/^[1-9][0-9]{5}$/', $numeroRoute) === 1) {
            $courant = Campus::query()->ouvert()
                ->where('institution_id', $mandat->institution_id)
                ->where('public_number', $numeroRoute)
                ->first();
            if ($courant) {
                return $courant;
            }
        }

        return Campus::query()->ouvert()
            ->where('institution_id', $mandat->institution_id)
            ->whereNotNull('public_number')
            ->orderByRaw("case publication when 'publiee' then 0 else 1 end")
            ->orderBy('public_number')
            ->orderBy('id')
            ->first();
    }

    /** L'accueil de l'école, juste après l'acceptation. L'école a sa propre adresse : un message de session n'y suivrait pas. */
    public static function bienvenue(SchoolMembership $mandat): string
    {
        $url = self::espace($mandat);

        return $url.(str_contains($url, '?') ? '&' : '?').'bienvenue=1';
    }

    public static function espace(SchoolMembership $mandat, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.espace', self::parametresSite($site, $mandat));
        }

        return route('ecole.espace', $mandat);
    }

    /**
     * Les adresses du menu, avec le choix de la fonction calculé une seule fois pour toutes.
     *
     * @return array{espace: string, page: ?string, questions: string, equipe: string, plus: string}
     */
    public static function menu(SchoolMembership $mandat, ?Campus $page): array
    {
        $site = self::siteReference($mandat, $page);
        if ($site && $site->public_number) {
            $parametres = self::parametresSite($site, $mandat);

            return [
                'espace' => route('ecole.page.espace', $parametres),
                'page' => $page ? route('ecole.page.hub', $parametres) : null,
                'questions' => route('ecole.page.questions.index', $parametres),
                'equipe' => route('ecole.page.equipe.index', $parametres),
                'plus' => route('ecole.page.plus', $parametres),
            ];
        }

        return [
            'espace' => route('ecole.espace', $mandat),
            'page' => null,
            'questions' => route('ecole.dialogue.index', $mandat),
            'equipe' => route('equipe.index', $mandat),
            'plus' => route('ecole.plus', $mandat),
        ];
    }

    public static function maPage(Campus $site, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.ma-page', $site);
        }
        if ($site->public_number) {
            return route('ecole.page.hub', self::parametresSite($site, $mandat));
        }

        return route('ecole.ma-page', [$mandat, $site]);
    }

    /** La réponse de l'école à sa page entière, avant la mise en ligne : « repondre », ou « photo » pour voir une photo proposée. */
    public static function pageProposee(Campus $site, SchoolMembership $mandat, string $geste, string $id): string
    {
        $cle = $geste === 'photo' ? 'rubrique' : 'proposition';

        return $site->public_number
            ? route('ecole.page.proposee.'.$geste, self::parametresSite($site, $mandat, [$cle => $id]))
            : route('ecole.ma-page.proposee.'.$geste, ['mandat' => $mandat->id, 'site' => $site->id, $cle => $id]);
    }

    public static function apercuFamille(Campus $site, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.apercu-famille', $site);
        }
        if ($site->public_number) {
            return route('ecole.page.apercu', self::parametresSite($site, $mandat));
        }

        return route('ecole.ma-page.apercu', [$mandat, $site]);
    }

    public static function historique(Campus $site, SchoolMembership $mandat): string
    {
        return $site->public_number
            ? route('ecole.page.historique', self::parametresSite($site, $mandat))
            : route('ecole.ma-page.historique', [$mandat, $site]);
    }

    public static function retraitUrgent(Campus $site, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.retrait-urgent', $site);
        }
        if ($site->public_number) {
            return route('ecole.page.retrait-urgent', self::parametresSite($site, $mandat));
        }

        return route('ecole.ma-page.retrait-urgent', [$mandat, $site]);
    }

    public static function rubrique(Campus $site, string $rubrique, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.site', [$site, $rubrique]);
        }
        if ($site->public_number) {
            return route('ecole.page.rubrique', self::parametresSite($site, $mandat, [
                'slug' => CampusSectionProposal::slugPour($rubrique),
            ]));
        }

        return route('ecole.rubriques.site', [$mandat, $site, $rubrique]);
    }

    /** @param array<string,string> $extra Le choix de la fonction, s'il est déjà dans l'adresse, y reste. */
    public static function avec(string $adresse, array $extra): string
    {
        return $adresse.(str_contains($adresse, '?') ? '&' : '?').http_build_query($extra);
    }

    /** Le formulaire, rouvert avec ce que contenait une demande refusée. Un retrait n'a pas de texte à reprendre : son suivi suffit. */
    public static function reprendre(Campus $site, CampusSectionProposal|ProgramProposal|PublicationAgreement $item, SchoolMembership $mandat): string
    {
        $avec = fn (string $adresse): string => self::avec($adresse, ['reprendre' => $item->id]);

        return match (true) {
            $item instanceof PublicationAgreement => self::accords($site, $item->section, $mandat, ['reprendre' => $item->id]).'#donner',
            $item instanceof ProgramProposal => in_array($item->operation, ['creer', 'corriger', 'ajouter_groupe', 'modifier_groupe'], true) && ($item->operation === 'creer' || $item->formation?->retired_at === null)
                ? $avec(self::formationsPreparer($site, $item->operation, $item->program_id, $item->session_code, $mandat)) : self::formations($site, $mandat).'#suivi',
            $item->urgent => self::avec(self::maPage($site, $mandat), ['retrait' => $item->section]).'#titre-retrait-urgent',
            ! array_key_exists($item->section, CampusSectionProposal::RUBRIQUES) => self::maPage($site, $mandat),
            $item->operation === 'enregistrer' => $avec(self::rubrique($site, $item->section, $mandat)).'#formulaire-rubrique',
            default => self::rubrique($site, $item->section, $mandat).'#suivi',
        };
    }

    /** Le lieu, quand la personne en tient plusieurs. */
    public static function lieux(SchoolMembership $mandat, Campus $site): string
    {
        return route('ecole.page.lieux', self::parametresSite($site, $mandat));
    }

    public static function rubriqueEnregistrer(Campus $site, string $rubrique, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.enregistrer', [$site, $rubrique]);
        }
        if ($site->public_number) {
            return route('ecole.page.rubrique.enregistrer', self::parametresSite($site, $mandat, [
                'slug' => CampusSectionProposal::slugPour($rubrique),
            ]));
        }

        return route('ecole.rubriques.enregistrer', [$mandat, $site, $rubrique]);
    }

    public static function rubriqueRetirer(Campus $site, string $rubrique, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.retirer', [$site, $rubrique]);
        }
        if ($site->public_number) {
            return route('ecole.page.rubrique.retirer', self::parametresSite($site, $mandat, [
                'slug' => CampusSectionProposal::slugPour($rubrique),
            ]));
        }

        return route('ecole.rubriques.retirer', [$mandat, $site, $rubrique]);
    }

    public static function rubriqueAgir(Campus $site, CampusSectionProposal $item, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.agir', [$site, $item]);
        }
        if ($site->public_number) {
            return route('ecole.page.rubrique.agir', self::parametresSite($site, $mandat, [
                'proposition' => $item->id,
            ]));
        }

        return route('ecole.rubriques.agir', [$mandat, $site, $item]);
    }

    /** L'image d'une demande : celle qu'elle propose, ou avec « avant » celle qu'elle remplace ou retire. */
    public static function rubriqueApercu(Campus $site, CampusSectionProposal $item, ?SchoolMembership $mandat = null, ?string $image = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.apercu', array_filter([$site, $item, 'image' => $image]));
        }
        if ($site->public_number) {
            return route('ecole.page.rubrique.apercu', self::parametresSite($site, $mandat, array_filter([
                'proposition' => $item->id, 'image' => $image,
            ])));
        }

        return route('ecole.rubriques.apercu', array_filter([$mandat, $site, $item, 'image' => $image]));
    }

    public static function formations(Campus $site, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.formations.site', $site);
        }
        if ($site->public_number) {
            return route('ecole.page.formations', self::parametresSite($site, $mandat));
        }

        return route('ecole.formations.site', [$mandat, $site]);
    }

    public static function formationsPreparer(
        Campus $site,
        string $operation,
        CampusProgram|string|null $formation = null,
        ?string $groupe = null,
        ?SchoolMembership $mandat = null,
    ): string {
        $formationId = $formation instanceof CampusProgram ? $formation->id : $formation;
        if ($mandat === null) {
            return route('admin.formations.preparer', array_filter([
                'site' => $site->id,
                'operation' => $operation,
                'formation' => $formationId,
                'groupe' => $groupe,
            ], fn (mixed $v): bool => $v !== null));
        }
        if ($site->public_number) {
            return route('ecole.page.formations.preparer', self::parametresSite($site, $mandat, array_filter([
                'operation' => $operation,
                'formation' => $formationId,
                'groupe' => $groupe,
            ], fn (mixed $v): bool => $v !== null)));
        }

        return route('ecole.formations.preparer', array_filter([
            'mandat' => $mandat->id,
            'site' => $site->id,
            'operation' => $operation,
            'formation' => $formationId,
            'groupe' => $groupe,
        ], fn (mixed $v): bool => $v !== null));
    }

    public static function formationsAgir(Campus $site, ProgramProposal $item, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.formations.agir', [$site, $item]);
        }
        if ($site->public_number) {
            return route('ecole.page.formations.agir', self::parametresSite($site, $mandat, [
                'proposition' => $item->id,
            ]));
        }

        return route('ecole.formations.agir', [$mandat, $site, $item]);
    }

    public static function confirmer(Campus $site, SchoolMembership $mandat): string
    {
        if ($site->public_number) {
            return route('ecole.page.confirmer', self::parametresSite($site, $mandat));
        }

        return route('accords.confirmer', [$mandat, $site]);
    }

    /** @param array<string,mixed> $extra */
    public static function accords(Campus $site, RubriquePublique $rubrique, SchoolMembership $mandat, array $extra = []): string
    {
        if ($site->public_number) {
            return route('ecole.page.accords.index', self::parametresSite($site, $mandat, ['rubrique' => $rubrique->value] + $extra));
        }

        return route('accords.index', ['mandat' => $mandat->id, 'site' => $site->id, 'rubrique' => $rubrique->value] + $extra);
    }

    public static function accordsDonner(Campus $site, RubriquePublique $rubrique, SchoolMembership $mandat): string
    {
        if ($site->public_number) {
            return route('ecole.page.accords.donner', self::parametresSite($site, $mandat, ['rubrique' => $rubrique->value]));
        }

        return route('accords.donner', [$mandat, $site, $rubrique]);
    }

    public static function fraisPreparer(Campus $site, SchoolMembership $mandat): string
    {
        return $site->public_number ? route('ecole.page.accords.preparer', self::parametresSite($site, $mandat)) : route('accords.preparer', [$mandat, $site]);
    }

    public static function accordsRetirer(Campus $site, RubriquePublique $rubrique, PublicationAgreement $item, SchoolMembership $mandat): string
    {
        if ($site->public_number) {
            return route('ecole.page.accords.retirer', self::parametresSite($site, $mandat, ['rubrique' => $rubrique->value, 'id' => $item->id]));
        }

        return route('accords.retirer', [$mandat, $site, $rubrique, $item]);
    }

    /** Un ancien prix ne paraît que sur une page publiée : elle a toujours son numéro. */
    public static function retirerAncienPrix(Campus $site, SchoolMembership $mandat): string
    {
        return route('ecole.page.accords.retirer-ancien-prix', self::parametresSite($site, $mandat));
    }

    /** Un accord ne se note que pour une page publiée : elle a toujours son numéro. */
    public static function accordsConfirmer(Campus $site, PublicationAgreement $item, SchoolMembership $mandat): string
    {
        return route('ecole.page.accords.confirmer', self::parametresSite($site, $mandat, ['rubrique' => $item->section->value, 'id' => $item->id]));
    }

    public static function questions(SchoolMembership $mandat, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.questions.index', self::parametresSite($site, $mandat));
        }

        return route('ecole.dialogue.index', $mandat);
    }

    public static function question(SchoolMembership $mandat, SchoolEnquiry $message, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.questions.lire', self::parametresSite($site, $mandat, ['id' => $message->id]));
        }

        return route('ecole.dialogue.lire', [$mandat, $message]);
    }

    public static function questionRepondre(SchoolMembership $mandat, SchoolEnquiry $message, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.questions.repondre', self::parametresSite($site, $mandat, ['id' => $message->id]));
        }

        return route('ecole.dialogue.repondre', [$mandat, $message]);
    }

    public static function questionClore(SchoolMembership $mandat, SchoolEnquiry $message, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.questions.clore', self::parametresSite($site, $mandat, ['id' => $message->id]));
        }

        return route('ecole.dialogue.clore', [$mandat, $message]);
    }

    public static function questionSignaler(SchoolMembership $mandat, SchoolEnquiry $message, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.questions.signaler', self::parametresSite($site, $mandat, ['id' => $message->id]));
        }

        return route('ecole.dialogue.signaler', [$mandat, $message]);
    }

    public static function equipe(SchoolMembership $mandat, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.index', self::parametresSite($site, $mandat));
        }

        return route('equipe.index', $mandat);
    }

    public static function equipeInviter(SchoolMembership $mandat, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.inviter', self::parametresSite($site, $mandat));
        }

        return route('equipe.inviter', $mandat);
    }

    public static function equipeModifier(SchoolMembership $mandat, SchoolMembership $membre, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.modifier', self::parametresSite($site, $mandat, ['membre' => $membre->id]));
        }

        return route('equipe.modifier', [$mandat, $membre]);
    }

    public static function equipeQuestions(SchoolMembership $mandat, SchoolMembership $membre, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.questions', self::parametresSite($site, $mandat, ['membre' => $membre->id]));
        }

        return route('equipe.questions', [$mandat, $membre]);
    }

    public static function equipeHistorique(SchoolMembership $mandat, SchoolMembership $membre, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.historique', self::parametresSite($site, $mandat, ['membre' => $membre->id]));
        }

        return route('equipe.historique', [$mandat, $membre]);
    }

    /** @param array<string,mixed> $extra */
    public static function fonctions(SchoolMembership $mandat, array $extra = [], ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.fonctions.index', self::parametresSite($site, $mandat, $extra));
        }

        return route('fonctions.index', ['mandat' => $mandat->id] + $extra);
    }

    public static function fonctionsAdapter(SchoolMembership $mandat, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.fonctions.adapter', self::parametresSite($site, $mandat));
        }

        return route('fonctions.adapter', $mandat);
    }

    public static function invitations(SchoolMembership $mandat, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.invitations.index', self::parametresSite($site, $mandat));
        }

        return route('ecole.invitations.index', ['mandat' => $mandat->id]);
    }

    /** Plusieurs invitations d'un coup : la liste, puis « verifier » ou « envoyer ». */
    public static function invitationsPlusieurs(SchoolMembership $mandat, ?string $geste = null): string
    {
        $site = self::siteReference($mandat);
        $route = 'invitations.plusieurs'.($geste ? '.'.$geste : '');

        return $site && $site->public_number
            ? route('ecole.page.'.$route, self::parametresSite($site, $mandat))
            : route('ecole.'.$route, ['mandat' => $mandat->id]);
    }

    public static function invitationsStore(SchoolMembership $mandat, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.invitations.store', self::parametresSite($site, $mandat));
        }

        return route('ecole.invitations.store', ['mandat' => $mandat->id]);
    }

    public static function invitationsAnnuler(SchoolMembership $mandat, SchoolInvitation $invitation, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.invitations.annuler', self::parametresSite($site, $mandat, ['invitation' => $invitation->id]));
        }

        return route('ecole.invitations.annuler', [$invitation, 'mandat' => $mandat->id]);
    }

    public static function invitationsRenvoyer(SchoolMembership $mandat, SchoolInvitation $invitation, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.invitations.renvoyer', self::parametresSite($site, $mandat, ['invitation' => $invitation->id]));
        }

        return route('ecole.invitations.renvoyer', [$invitation, 'mandat' => $mandat->id]);
    }

    public static function difficultes(SchoolMembership $mandat, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.difficultes.index', self::parametresSite($site, $mandat));
        }

        return route('aide.direction.index', $mandat);
    }

    public static function difficultesRepondre(SchoolMembership $mandat, AccessCase $cas, ?Campus $contexte = null): string
    {
        $site = self::siteReference($mandat, $contexte);
        if ($site && $site->public_number) {
            return route('ecole.page.difficultes.repondre', self::parametresSite($site, $mandat, ['id' => $cas->id]));
        }

        return route('aide.direction.repondre', [$mandat, $cas]);
    }

    /**
     * N'ajoute `?mandat=` que si le compte porte plusieurs mandats actifs sur le même site,
     * afin de garder des adresses 100 % lisibles pour tous les autres cas tout en préservant
     * l'isolation de deux onglets ouverts sur des rôles différents.
     *
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private static function parametresSite(Campus $site, SchoolMembership $mandat, array $extra = []): array
    {
        $parametres = ['numero' => (string) $site->public_number] + $extra;
        if ($mandat->estIntervention()) {
            return $parametres;
        }
        $plusieurs = SchoolMembership::query()
            ->open()
            ->where('user_id', $mandat->user_id)
            ->covering($site)
            ->limit(2)
            ->count() > 1;

        if ($plusieurs) {
            $parametres['mandat'] = $mandat->id;
        }

        return $parametres;
    }
}
