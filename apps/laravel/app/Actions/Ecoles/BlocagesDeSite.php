<?php

namespace App\Actions\Ecoles;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Rubriques\PhotoRetiree;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusMedia;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\Institution;
use App\Models\PageConfirmation;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\RelayMission;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ce qui empêche un lieu de changer d'école, ou deux fiches de se réunir. La simulation et le geste lisent cette liste, et elle seule.
 *
 * La base refuse d'elle-même pour les comptes, les questions et les inscriptions. Pour les groupes d'élèves, les accords ou les
 * demandes d'accès, elle ne connaît que le lieu : c'est ici, et seulement ici, que le déplacement s'arrête.
 */
final class BlocagesDeSite
{
    public function __construct(private readonly ComparerFiches $comparer) {}

    /** Une seule ligne suffit, même close : ces liens nomment une personne et son école. */
    private const LIENS = [
        'school_memberships' => 'Un compte est lié à ce lieu, ou l’a été : il ne change pas d’école sans la personne.',
        'school_invitations' => 'Une invitation a été envoyée pour ce lieu : elle nomme son école.',
        'school_ownerships' => 'Un promoteur est lié à ce lieu, ou l’a été.',
        'school_functions' => 'L’école a créé une fonction de son équipe pour ce lieu.',
        'page_proposals' => 'Le compte de l’école a proposé des horaires pour ce lieu.',
        'school_enquiries' => 'Une famille a posé une question à cette école pour ce lieu.',
        'governance_cases' => 'Un désaccord a porté sur ce lieu : il reste avec son école.',
        'enrollments' => 'Un élève est inscrit dans ce lieu.',
        'academic_groups' => 'Une classe ou un groupe d’élèves existe dans ce lieu.',
        'academic_links' => 'Un élève ou un parent a demandé à être relié à ce lieu.',
    ];

    /**
     * @param  string|null  $cle  la clé que porterait ce lieu ; sans elle, celle de son nom et de son adresse
     * @return list<string> vide quand rien ne s'oppose au déplacement
     */
    public function deplacement(Campus $site, Institution $arrivee, ?string $cle = null): array
    {
        $depart = $site->institution;
        if ($site->institution_id === $arrivee->id) {
            return ['Ce lieu est déjà dans cette école.'];
        }
        $restants = Campus::query()->where('institution_id', $depart->id)->whereKeyNot($site->id);

        return array_values(array_filter([
            DesaccordOuvert::sur($site) ? 'Un désaccord est ouvert sur qui dirige « '.$depart->name.' » : attends qu’il soit réglé.' : null,
            DesaccordOuvert::surEcole($arrivee->id) ? 'Un désaccord est ouvert sur qui dirige « '.$arrivee->name.' » : attends qu’il soit réglé.' : null,
            $this->identique($site, $arrivee, $cle) ? 'Un lieu avec le même nom et la même adresse est déjà enregistré pour « '.$arrivee->name.' » : c’est peut-être la même fiche en double.' : null,
            ...$this->liens($site),
            $this->toute($depart) ? 'Un compte, une invitation ou un promoteur couvre toute l’école « '.$depart->name.' », donc aussi ce lieu.' : null,
            $this->toute($arrivee) ? 'Un compte, une invitation ou un promoteur couvre toute l’école « '.$arrivee->name.' » : ce lieu passerait sous sa responsabilité sans que personne l’ait demandé.' : null,
            $this->directionUnique($depart, $site) ? 'À « '.$depart->name.' », il ne resterait qu’un lieu : sa direction parlerait alors pour toute l’école.' : null,
            $this->directionUnique($arrivee) ? 'À « '.$arrivee->name.' », la direction du seul lieu parle pour toute l’école : avec un lieu de plus, elle ne le pourrait plus.' : null,
            $this->demandes($site) ? 'Un changement attend encore d’être relu, publié ou vérifié en ligne : termine-le d’abord.' : null,
            PublicationAgreement::query()->where('campus_id', $site->id)->whereNull('closed_at')->exists() ? 'Un accord pour le numéro ou les prix est en cours : aucun accord ne change d’école.' : null,
            $site->public_phone !== null || $site->public_phone_agreed_on !== null ? 'Le numéro public porte un accord donné par l’école de départ.' : null,
            CampusFee::query()->where('campus_id', $site->id)->whereNull('retired_at')->whereNotNull('confirmed_on')->exists() ? 'Des prix portent un accord donné par l’école de départ.' : null,
            PageConfirmation::query()->where('campus_id', $site->id)->whereNull('closed_at')->exists() ? 'L’école de départ a dit oui à cette page.' : null,
            filled($site->statement_body) ? 'La page porte le mot de la direction de l’école de départ.' : null,
            $this->retraits($site, $restants->exists()) ? 'Une photo, un logo ou un mot a été retiré d’urgence ici : ce retrait protège toute l’école de départ.' : null,
            RepresentationRequest::query()->ouvertes()->where('campus_id', $site->id)->exists() ? 'Quelqu’un demande à représenter ce lieu : réponds d’abord.' : null,
            AccessCase::query()->where('campus_id', $site->id)->whereIn('status', AccessCase::OUVERTES)->exists() ? 'Une demande d’aide sur un accès à ce lieu attend une réponse.' : null,
            RelayMission::query()->where('campus_id', $site->id)->where('status', 'ouverte')->exists() ? 'Un relais doit encore visiter ce lieu : attends sa visite, ou annule-la.' : null,
        ]));
    }

    /**
     * Ce qui empêche de réunir deux brouillons. Aucune des deux fiches n'a, ni n'a eu, de compte, d'accord ou d'élève.
     *
     * @return list<string>
     */
    public function fusion(Campus $range, Campus $reste): array
    {
        if ($range->id === $reste->id) {
            return ['C’est la même fiche.'];
        }
        $fiches = [$range, $reste];
        $brouillons = array_filter($fiches, fn (Campus $site): bool => $site->publication !== Publication::Brouillon);
        if ($brouillons !== []) {
            return array_values(array_map(fn (Campus $site): string => '« '.FusionnerBrouillons::nommer($site).' » n’est pas un brouillon : seules deux fiches en brouillon se réunissent ici.', $brouillons));
        }
        $raisons = $range->public_number !== null && $reste->public_number === null
            ? ['« '.$range->institution->name.' » a déjà un numéro public (nº '.$range->public_number.') : c’est elle qui doit rester. Ouvre l’autre fiche et choisis celle-ci.'] : [];
        foreach ($fiches as $site) {
            $raisons = [...$raisons, ...array_map(fn (string $raison): string => 'Fiche « '.$site->nomEtVille($fiches).' » de « '.$site->institution->name.' » : '.Str::lcfirst($raison), $this->attaches($site))];
        }
        $melees = $this->comparer->melees($range, $reste);

        return array_values(array_unique([...$raisons,
            ...($this->directionUnique($range->institution, $range) ? ['À « '.$range->institution->name.' », il ne resterait qu’un lieu : sa direction parlerait alors pour toute l’école.'] : []),
            ...($melees === [] ? [] : ['Chaque fiche dit de la formation « '.implode(' », « ', $melees).' » une chose que l’autre ne dit pas : complète d’abord l’une des deux.'])]));
    }

    /** @return list<string> ce qui est arrivé depuis à la fiche qui reste, et que l'annulation déplacerait */
    public function retourDeFusion(Campus $site): array
    {
        return array_values(array_filter([
            DesaccordOuvert::sur($site) ? 'Un désaccord est ouvert sur qui dirige « '.$site->institution->name.' » : attends qu’il soit réglé.' : null,
            ...$this->liens($site),
            $this->toute($site->institution) ? 'Un compte, une invitation ou un promoteur couvre maintenant toute l’école.' : null,
        ]));
    }

    /** @return list<string> */
    private function liens(Campus $site): array
    {
        return array_values(array_filter(array_map(fn (string $table, string $phrase): ?string => DB::table($table)->where('campus_id', $site->id)->exists() ? $phrase : null, array_keys(self::LIENS), self::LIENS)));
    }

    /** @return list<string> */
    private function attaches(Campus $site): array
    {
        $formations = DB::table('campus_programs')->where('campus_id', $site->id)->select('id');

        return array_values(array_filter([
            DesaccordOuvert::sur($site) ? 'Un désaccord est ouvert sur qui dirige cette école.' : null,
            ...$this->liens($site),
            $this->toute($site->institution) ? 'Un compte, une invitation ou un promoteur couvre toute cette école.' : null,
            $this->demandes($site) ? 'Un changement attend encore d’être relu, publié ou vérifié en ligne.' : null,
            PublicationAgreement::query()->where('campus_id', $site->id)->whereNull('closed_at')->exists() ? 'Un accord pour le numéro ou les prix est en cours.' : null,
            $site->public_phone !== null || $site->public_phone_agreed_on !== null ? 'Le numéro public porte un accord.' : null,
            CampusFee::query()->where('campus_id', $site->id)->whereNull('retired_at')->exists() ? 'Des prix portent un accord.' : null,
            DB::table('campus_fees')->whereIn('program_id', $formations)->whereNotNull('retired_at')->exists() ? 'Un ancien prix est encore rangé avec une formation.' : null,
            PageConfirmation::query()->where('campus_id', $site->id)->whereNull('closed_at')->exists() ? 'L’école a dit oui à cette page.' : null,
            filled($site->statement_body) ? 'Elle porte le mot de la direction.' : null,
            CampusSectionProposal::query()->where('campus_id', $site->id)->where('operation', 'retirer')->where('urgent', true)->whereIn('status', PhotoRetiree::TIENNENT)->exists()
                ? 'Un numéro, une photo ou un mot a été retiré d’urgence : une fusion ne doit pas le faire revenir.' : null,
            PublicRequest::query()->where('campus_id', $site->id)->where('kind', 'retrait')->whereNull('closed_at')->exists() ? 'Une demande de retrait attend encore une réponse.' : null,
            RepresentationRequest::query()->ouvertes()->where('campus_id', $site->id)->exists() ? 'Quelqu’un demande à représenter ce lieu : réponds d’abord.' : null,
            AccessCase::query()->where('campus_id', $site->id)->whereIn('status', AccessCase::OUVERTES)->exists() ? 'Une demande d’aide sur un accès attend une réponse.' : null,
            RelayMission::query()->where('campus_id', $site->id)->where('status', 'ouverte')->exists() ? 'Un relais doit encore visiter ce lieu.' : null,
        ]));
    }

    /** Un droit en cours qui couvre tous les lieux d'une école : il s'étendrait à un lieu qui arrive, et quitterait un lieu qui part. */
    private function toute(Institution $ecole): bool
    {
        return SchoolMembership::query()->where('institution_id', $ecole->id)->whereNull('campus_id')->whereNull('revoked_at')->exists()
            || SchoolOwnership::query()->where('institution_id', $ecole->id)->whereNull('campus_id')->whereNull('revoked_at')->exists()
            || SchoolInvitation::query()->pending()->where('institution_id', $ecole->id)->whereNull('campus_id')->exists();
    }

    /** La direction du seul lieu d'une école parle pour elle : le nombre de lieux change donc ce qu'elle peut faire. */
    private function directionUnique(Institution $ecole, ?Campus $sans = null): bool
    {
        $restent = Campus::query()->active()->where('institution_id', $ecole->id)->when($sans, fn ($q) => $q->whereKeyNot($sans->id))->pluck('id');

        return $restent->count() === 1
            && SchoolMembership::query()->whereIn('campus_id', $restent)->whereNull('revoked_at')->where('role', RoleEcole::Directeur)->exists();
    }

    private function demandes(Campus $site): bool
    {
        return CampusSectionProposal::query()->where('campus_id', $site->id)->whereIn('status', [...CampusSectionProposal::EN_COURS, ...CampusSectionProposal::A_VERIFIER])->exists()
            || ProgramProposal::query()->where('campus_id', $site->id)->whereIn('status', [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS, ...ProgramProposal::A_VERIFIER])->exists()
            || CampusPublicationProposal::query()->where('campus_id', $site->id)->whereIn('status', [...CampusPublicationProposal::OUVERTES, ...CampusPublicationProposal::A_VERIFIER])->exists();
    }

    /** Le mot et le logo sont à toute l'école ; une photo d'un lieu ne protège les autres que s'il en reste. */
    private function retraits(Campus $site, bool $resteDesLieux): bool
    {
        $retraits = CampusSectionProposal::query()->where('campus_id', $site->id)->where('operation', 'retirer')->where('urgent', true)
            ->whereIn('status', PhotoRetiree::TIENNENT)->whereIn('section', ['mot_direction', 'photos'])->get(['id', 'section', 'target_key']);

        return $retraits->contains('section', 'mot_direction')
            || ($resteDesLieux && $retraits->isNotEmpty())
            || CampusMedia::query()->whereKey($retraits->pluck('target_key')->filter(fn (?string $cible): bool => Str::isUuid($cible))->all())->whereNotNull('institution_id')->exists();
    }

    private function identique(Campus $site, Institution $arrivee, ?string $cle): bool
    {
        $cle ??= ReconnaitreEcole::cle($arrivee->name, $site->city, $site->district, $site->label);

        return Campus::withTrashed()->where('registration_key', $cle)->whereKeyNot($site->id)->exists()
            || Campus::query()->where('institution_id', $arrivee->id)->get(['id', 'city', 'district', 'label'])
                ->contains(fn (Campus $autre): bool => ReconnaitreEcole::cle($arrivee->name, $autre->city, $autre->district, $autre->label) === $cle);
    }
}
