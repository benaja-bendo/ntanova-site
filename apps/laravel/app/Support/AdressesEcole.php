<?php

namespace App\Support;

use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolEnquiry;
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

    public static function espace(SchoolMembership $mandat): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.espace', self::parametresSite($site, $mandat));
        }

        return route('ecole.espace', $mandat);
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

    public static function rubriqueApercu(Campus $site, CampusSectionProposal $item, ?SchoolMembership $mandat = null): string
    {
        if ($mandat === null) {
            return route('admin.rubriques.apercu', [$site, $item]);
        }
        if ($site->public_number) {
            return route('ecole.page.rubrique.apercu', self::parametresSite($site, $mandat, [
                'proposition' => $item->id,
            ]));
        }

        return route('ecole.rubriques.apercu', [$mandat, $site, $item]);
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

    public static function accordsRetirer(Campus $site, RubriquePublique $rubrique, PublicationAgreement $item, SchoolMembership $mandat): string
    {
        if ($site->public_number) {
            return route('ecole.page.accords.retirer', self::parametresSite($site, $mandat, ['rubrique' => $rubrique->value, 'id' => $item->id]));
        }

        return route('accords.retirer', [$mandat, $site, $rubrique, $item]);
    }

    public static function questions(SchoolMembership $mandat): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.questions.index', self::parametresSite($site, $mandat));
        }

        return route('ecole.dialogue.index', $mandat);
    }

    public static function question(SchoolMembership $mandat, SchoolEnquiry $message): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.questions.lire', self::parametresSite($site, $mandat, ['id' => $message->id]));
        }

        return route('ecole.dialogue.lire', [$mandat, $message]);
    }

    public static function questionRepondre(SchoolMembership $mandat, SchoolEnquiry $message): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.questions.repondre', self::parametresSite($site, $mandat, ['id' => $message->id]));
        }

        return route('ecole.dialogue.repondre', [$mandat, $message]);
    }

    public static function questionClore(SchoolMembership $mandat, SchoolEnquiry $message): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.questions.clore', self::parametresSite($site, $mandat, ['id' => $message->id]));
        }

        return route('ecole.dialogue.clore', [$mandat, $message]);
    }

    public static function questionSignaler(SchoolMembership $mandat, SchoolEnquiry $message): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.questions.signaler', self::parametresSite($site, $mandat, ['id' => $message->id]));
        }

        return route('ecole.dialogue.signaler', [$mandat, $message]);
    }

    public static function equipe(SchoolMembership $mandat): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.index', self::parametresSite($site, $mandat));
        }

        return route('equipe.index', $mandat);
    }

    public static function equipeInviter(SchoolMembership $mandat): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.inviter', self::parametresSite($site, $mandat));
        }

        return route('equipe.inviter', $mandat);
    }

    public static function equipeModifier(SchoolMembership $mandat, SchoolMembership $membre): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.modifier', self::parametresSite($site, $mandat, ['membre' => $membre->id]));
        }

        return route('equipe.modifier', [$mandat, $membre]);
    }

    public static function equipeQuestions(SchoolMembership $mandat, SchoolMembership $membre): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.questions', self::parametresSite($site, $mandat, ['membre' => $membre->id]));
        }

        return route('equipe.questions', [$mandat, $membre]);
    }

    public static function equipeHistorique(SchoolMembership $mandat, SchoolMembership $membre): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.equipe.historique', self::parametresSite($site, $mandat, ['membre' => $membre->id]));
        }

        return route('equipe.historique', [$mandat, $membre]);
    }

    /** @param array<string,mixed> $extra */
    public static function fonctions(SchoolMembership $mandat, array $extra = []): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.fonctions.index', self::parametresSite($site, $mandat, $extra));
        }

        return route('fonctions.index', ['mandat' => $mandat->id] + $extra);
    }

    public static function fonctionsAdapter(SchoolMembership $mandat): string
    {
        $site = $mandat->campus;
        if ($site && $site->public_number) {
            return route('ecole.page.fonctions.adapter', self::parametresSite($site, $mandat));
        }

        return route('fonctions.adapter', $mandat);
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
