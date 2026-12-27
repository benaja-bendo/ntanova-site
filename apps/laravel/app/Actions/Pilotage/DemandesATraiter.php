<?php

namespace App\Actions\Pilotage;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\NumeroEnseigne;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Demandes\LigneATraiter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as Requete;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Ce qui attend NTanova aujourd'hui : chaque demande une seule fois, sous un seul filtre, selon les droits de la personne.
 * Avec un site, la même file pour une seule école : son dossier et l'accueil ne peuvent pas se contredire.
 * Ce qui attend l'école, un relais ou le contrôle automatique n'est pas ici. Le nombre et la liste sortent du même calcul.
 */
final class DemandesATraiter
{
    public const FILTRES = ['relire' => 'À relire', 'publier' => 'À publier', 'verifier' => 'À vérifier', 'messages' => 'Messages'];

    public const RIEN = ['relire' => 'Rien à relire', 'publier' => 'Rien à publier', 'verifier' => 'Rien à vérifier', 'messages' => 'Aucun message', self::RETARD => 'Aucune demande en retard'];

    /** À travers tous les filtres : ce qui attend depuis trop longtemps. Une demande mise en attente ou retenue par un désaccord n'est pas en retard. */
    public const RETARD = 'retard';

    public const JOURS_DE_RETARD = 7;

    /** L'état d'une demande qui n'en a pas de plus précis. */
    public const ETATS = ['relire' => 'À relire', 'publier' => 'À publier', 'verifier' => 'À vérifier', 'messages' => 'À lire'];

    /** Ni comptée ni listée : un désaccord est ouvert sur l'école. Elle garde sa date, et reprend sa place quand il se ferme. */
    public const GARDEE = 'gardee';

    public const PAR_PAGE = 20;

    /** Ce qu'une adresse peut désigner : une source, puis un identifiant. */
    public const CLE = '/^[a-z]{4,20}\.[0-9A-Za-z-]{8,40}$/D';

    /** L'ordre de la journée : les retraits, les corrections, les relevés, les accès, les messages. */
    private const RETRAIT = 0;

    private const CORRECTION = 1;

    private const RELEVE = 2;

    private const ACCES = 3;

    private const MESSAGE = 4;

    /** La place d'une demande. Aucun geste de NTanova ne la change, sauf « Mettre en attente ». */
    private const ORDRE = ['rang', 'pause', 'depuis', 'id'];

    public function __construct(private LignesATraiter $lignes, private NumeroEnseigne $enseigne) {}

    /**
     * @param  key-of<self::FILTRES>|'retard'|null  $filtre
     * @param  list<string>  $gestes
     * @return array{retard: array{nombre:int, recentes:int}, nombres: array<string,int>, lignes: LengthAwarePaginator<int,LigneATraiter>, premierRetrait: ?string, enAttente: Collection<int,PublicationAgreement>, gardees: list<LigneATraiter>, nombreGardees: int}
     */
    public function lire(User $acteur, array $gestes, ?string $filtre = null, int $page = 1, ?Campus $site = null): array
    {
        $file = $this->file($acteur, $gestes, $site);
        $nombres = array_fill_keys(array_keys(self::FILTRES), 0);
        $retard = ['nombre' => 0, 'recentes' => 0];
        $limite = now()->subDays(self::JOURS_DE_RETARD);
        foreach (DB::query()->fromSub($file, 'file')->groupBy('filtre')->selectRaw('filtre, count(*) as nombre, count(*) filter (where depuis < ? and not pause) as retard, count(*) filter (where depuis < ? and depuis >= ? and not pause) as recentes',
            [$limite, $limite, $limite->copy()->subDays(self::JOURS_DE_RETARD)])->get() as $compte) {
            $nombres[(string) $compte->filtre] = (int) $compte->nombre;
            if ($compte->filtre !== self::GARDEE) {
                $retard['nombre'] += (int) $compte->retard;
                $retard['recentes'] += (int) $compte->recentes;
            }
        }
        $gardees = $nombres[self::GARDEE] ?? 0;
        unset($nombres[self::GARDEE]);
        $total = match ($filtre) {
            null => array_sum($nombres),
            self::RETARD => $retard['nombre'],
            default => $nombres[$filtre],
        };
        // La dernière demande d'une page vient d'être décidée : la page d'avant, pas une page vide.
        $page = max(1, min($page, (int) ceil($total / self::PAR_PAGE)));
        $ordonnee = fn (): Requete => $this->ranger(DB::query()->fromSub($file, 'file')->where('filtre', '<>', self::GARDEE));
        $lignes = $ordonnee()->tap(fn (Requete $q) => $this->filtrer($q, $filtre))->forPage($page, self::PAR_PAGE)->get();
        $premier = $ordonnee()->where('rang', self::RETRAIT)->first();

        return [
            'retard' => $retard,
            'nombres' => ['tout' => array_sum($nombres)] + $nombres,
            'lignes' => new LengthAwarePaginator($this->lignes->charger($lignes, $acteur, $gestes), $total, self::PAR_PAGE, $page, [
                'path' => $site ? route('admin.catalogue.site', $site) : route('admin'), 'query' => array_filter(['filtre' => $filtre]),
            ]),
            'premierRetrait' => $premier === null ? null : $premier->source.'.'.$premier->id,
            'enAttente' => $this->enAttente($acteur, $gestes, $site),
            'gardees' => $gardees === 0 ? [] : $this->lignes->charger($this->ranger(DB::query()->fromSub($file, 'file')->where('filtre', self::GARDEE))->limit(self::PAR_PAGE)->get(), $acteur, $gestes),
            'nombreGardees' => $gardees,
        ];
    }

    /**
     * Une demande de cette file, sur cette page ou une autre ; rien si elle n'attend plus, ou si cette personne ne peut pas l'ouvrir.
     *
     * @param  list<string>  $gestes
     */
    public function trouver(User $acteur, array $gestes, string $cle, ?Campus $site = null): ?LigneATraiter
    {
        [$source, $id] = explode('.', $cle, 2);
        $trouvee = DB::query()->fromSub($this->file($acteur, $gestes, $site), 'file')->where('source', $source)->where('id', $id)->get();

        return $this->lignes->charger($trouvee, $acteur, $gestes)[0] ?? null;
    }

    /**
     * Où la liste reprend après cette demande : celle qui prendra sa place, même sur la page suivante, sinon celle d'avant.
     * Le calcul part de son rang, pas de l'écran : acceptée, elle a parfois déjà quitté le filtre.
     *
     * @param  key-of<self::FILTRES>|'retard'|null  $filtre
     * @param  list<string>  $gestes
     */
    public function voisine(User $acteur, array $gestes, ?string $filtre, string $cle, ?Campus $site = null): ?string
    {
        [$source, $id] = explode('.', $cle, 2);
        $file = $this->file($acteur, $gestes, $site);
        foreach (['>' => 'asc', '<' => 'desc'] as $cote => $sens) {
            $ici = DB::query()->fromSub($file, 'ici')->select(self::ORDRE)->where('source', $source)->where('id', $id);
            $voisine = $this->ranger(DB::query()->fromSub($file, 'file')->where('filtre', '<>', self::GARDEE)->tap(fn (Requete $q) => $this->filtrer($q, $filtre))
                ->whereRaw('('.implode(', ', self::ORDRE).") {$cote} ({$ici->toRawSql()})"), $sens)->first();
            if ($voisine !== null) {
                return $voisine->source.'.'.$voisine->id;
            }
        }

        return null;
    }

    /** Un filtre lu dans une adresse, s'il existe. */
    public static function filtre(mixed $filtre): ?string
    {
        return is_string($filtre) && ($filtre === self::RETARD || isset(self::FILTRES[$filtre])) ? $filtre : null;
    }

    private function filtrer(Requete $file, ?string $filtre): void
    {
        match ($filtre) {
            null => $file,
            self::RETARD => $file->where('depuis', '<', now()->subDays(self::JOURS_DE_RETARD))->where('pause', false),
            default => $file->where('filtre', $filtre),
        };
    }

    /** @param 'asc'|'desc' $sens */
    private function ranger(Requete $file, string $sens = 'asc'): Requete
    {
        foreach (self::ORDRE as $colonne) {
            $file->orderBy($colonne, $sens);
        }

        return $file;
    }

    /**
     * Prêts, mais cette personne ne peut pas finir seule. Lus une fois : la liste, la demande ouverte et sa voisine demandent la même chose.
     *
     * @param  list<string>  $gestes
     * @return Collection<int,PublicationAgreement>
     */
    private function enAttente(User $acteur, array $gestes, ?Campus $site): Collection
    {
        return once(fn (): Collection => in_array('publier', $gestes, true) ? $this->enseigne->accordsEnAttente($acteur, $site) : new Collection);
    }

    /**
     * Une seule requête pour toutes les sources, avec les mêmes conditions que les écrans où elles se décident.
     *
     * @param  list<string>  $gestes
     */
    private function file(User $acteur, array $gestes, ?Campus $site): Requete
    {
        $peut = fn (string ...$suffisants): bool => array_intersect($suffisants, $gestes) !== [];
        $visibles = fn (array $parEtat): array => array_keys(array_filter($parEtat));
        $corrections = $visibles(['envoyee' => $peut('relire'), 'acceptee' => $peut('publier'), 'confirmee' => $peut('publier'), 'echec' => $peut('relire', 'publier')]);
        // Une question que NTanova a préparée elle-même attend son auteur ; « contactée », elle attend l'école.
        $preparees = $visibles(['preparee' => $peut('relire'), 'recue' => $peut('relire')]);
        // Sans mandat, c'est NTanova qui a écrit la correction, et NTanova qui doit répondre à la précision.
        $ouPrecision = fn (Builder $q, array $etats): Builder => $q->where(fn (Builder $r) => $r->whereIn('status', $etats)
            ->when($peut('relire'), fn (Builder $p) => $p->orWhere(fn (Builder $n) => $n->where('status', 'precision')->whereNull('membership_id'))));
        $etat = "case when status = 'echec' then 'verifier' when status in ('envoyee', 'soumis', 'preparee', 'recue', 'precision') then 'relire' else 'publier' end";
        $actif = Campus::query()->active()->select('id');
        $enLigne = Campus::query()->publiques()->ouvert()->select('id');
        // Écrite par NTanova, une demande n'a pas de réponse de l'école : seul un mandat en porte une.
        $avecEcole = fn (string $modele, string $envoi = 'created_at'): string => 'case when membership_id is null then '.$envoi.' else '.$this->attente($modele, ['repondre', 'confirmer'], $envoi).' end';
        // Pendant un désaccord sur l'école, ce qui attendait d'être accepté ou publié attend sa fin.
        $enDesaccord = Campus::query()->whereIn('institution_id', DesaccordOuvert::ecoles())->select('id')->toRawSql();
        $selon = fn (string $filtre, array $gardes = DesaccordOuvert::CORRECTIONS, string $sauf = 'false'): string => "case when status in ('".implode("', '", $gardes)."') and not ({$sauf}) and campus_id in ({$enDesaccord}) then '".self::GARDEE."' else {$filtre} end";
        $branche = function (Builder $demandes, string $source, string|int ...$colonnes) use ($site): Requete {
            $lues = $this->branche($demandes, $source, ...$colonnes);

            return $site === null ? $lues : $this->duSite($lues, $source, $site);
        };
        $branches = [
            // Une rubrique contenue dans la page que l'école lit, ou vient de confirmer, se décide avec cette page.
            $branche($ouPrecision(CampusSectionProposal::query(), $corrections)->whereIn('campus_id', $actif)->whereRaw('not '.CampusPublicationProposal::contient('campus_section_proposals.id')), 'rubriques',
                $selon("case when urgent and status = 'envoyee' then 'verifier' else {$etat} end", sauf: "urgent and operation = 'retirer'"), 'case when urgent then '.self::RETRAIT.' else '.self::CORRECTION.' end', $avecEcole(CampusSectionProposal::class)),
            // Une formation acceptée ne se publie que sur une page déjà en ligne : avant, il n'y a rien à faire.
            $branche($ouPrecision(ProgramProposal::query(), [...$corrections, ...$preparees])
                ->whereIn('campus_id', $actif)->where(fn (Builder $q) => $q->whereNotIn('status', ['acceptee', 'confirmee'])->orWhereIn('campus_id', $enLigne)), 'formations', $selon($etat), self::CORRECTION, $avecEcole(ProgramProposal::class, 'coalesce(proposed_at, created_at)')),
            $branche(PageProposal::query()->whereIn('status', $corrections)->whereIn('campus_id', $actif), 'horaires', $selon($etat), self::CORRECTION, $avecEcole(PageProposal::class)),
            $branche(PublicationAgreement::query()->whereIn('status', $visibles(['soumis' => $peut('decider'), 'verifie' => $peut('publier'), 'echec' => $peut('relire', 'publier')]))
                ->whereNotIn('id', PublicationAgreement::query()->aConfirmer()->where('status', 'verifie')->select('id'))
                // Un numéro retiré ne se republie pas par la personne qui a noté l'accord : il est dans « En attente ».
                ->whereNotIn('id', $this->enAttente($acteur, $gestes, $site)->modelKeys())->whereIn('campus_id', $actif), 'accords', $selon($etat), self::CORRECTION, 'coalesce(confirmed_at, created_at)'),
            // Chez l'école, une page n'attend plus NTanova, sauf si elle a changé depuis : il faut alors la préparer de nouveau.
            $branche(CampusPublicationProposal::query()->where(fn (Builder $q) => $q
                ->whereIn('status', $visibles(['preparee' => $peut('relire'), 'acceptee' => $peut('publier'), 'confirmee' => $peut('publier'), 'echec' => $peut('relire', 'publier')]))
                ->when($peut('relire'), fn (Builder $r) => $r->orWhere(fn (Builder $d) => $d->depassees())))
                ->whereIn('campus_id', $actif), 'premiere',
                $selon("case when status in ('a_confirmer', 'confirmee') and ".CampusPublicationProposal::changee()." then 'relire' else {$etat} end", CampusPublicationProposal::OUVERTES), self::CORRECTION, $this->attente(CampusPublicationProposal::class, ['confirmer'])),
        ];
        if ($peut('decider')) {
            $branches[] = $branche(SchoolReport::query()->whereIn('status', ['soumis', 'examen']), 'releves', "'relire'", self::RELEVE,
                $this->attente(SchoolReport::class, ['repondre']));
        }
        if ($peut('acces')) {
            $branches[] = $branche(RepresentationRequest::query()->where('status', 'envoyee'), 'representation', "'verifier'", self::ACCES,
                $this->attente(RepresentationRequest::class, ['repondre']));
            $branches[] = $branche(GovernanceCase::query()->whereNull('closed_at'), 'gouvernance', "'verifier'", self::ACCES);
            $branches[] = $branche(RelayApplication::query()->where('status', 'attente'), 'candidatures', "'verifier'", self::ACCES);
        }
        foreach (['assister' => 'assistance', 'acces' => 'acces'] as $geste => $file) {
            if ($peut($geste)) {
                $branches[] = $branche(AccessCase::query()->dansLaFile($file)->whereIn('status', AccessCase::OUVERTES), $file, "'verifier'", self::ACCES);
            }
        }
        if ($acteur->traiteLesMessages()) {
            // Le retrait lancé depuis un message attend une autre personne : une seule ligne, la sienne.
            $branches[] = $branche(PublicRequest::query()->whereNull('closed_at')->whereNull('spam_since')->whereNotExists(CampusSectionProposal::query()
                ->whereColumn('public_request_id', 'public_requests.id')->whereIn('status', CampusSectionProposal::EN_COURS)->toBase()), 'messages',
                // Le retrait est décidé : il reste à répondre, comme pour un autre message.
                "case when kind = 'retrait' and decision is null then 'verifier' else 'messages' end", "case when kind = 'retrait' and decision is null then ".self::RETRAIT.' else '.self::MESSAGE.' end', 'received_at', "state = 'en_attente'");
        }

        $union = array_shift($branches);
        foreach ($branches as $suivante) {
            $union->unionAll($suivante);
        }

        return $union;
    }

    /** Un relevé pas encore rattaché et une candidature ne parlent d'aucune école connue ; un désaccord peut valoir pour tout l'établissement. */
    private function duSite(Requete $branche, string $source, Campus $site): Requete
    {
        return match ($source) {
            'releves', 'candidatures' => $branche->whereRaw('false'),
            'gouvernance' => $branche->where('institution_id', $site->institution_id)->where(fn (Requete $q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id)),
            default => $branche->where('campus_id', $site->id),
        };
    }

    /**
     * Depuis quand une demande attend NTanova : son envoi, ou la dernière réponse de la personne, lue dans le journal.
     *
     * @param  class-string<Model>  $modele
     * @param  list<string>  $reponses
     */
    private function attente(string $modele, array $reponses, string $envoi = 'created_at'): string
    {
        $modele = new $modele;
        $derniere = DB::table('activity_log')->selectRaw('max(activity_log.created_at)')->whereColumn('subject_id', $modele->getTable().'.id')
            ->where('subject_type', $modele->getMorphClass())->whereIn('event', $reponses);

        return "coalesce(({$derniere->toRawSql()}), {$envoi})";
    }

    /**
     * « pause » : NTanova l'a mise en attente. Elle reste dans son groupe, après les autres.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $demandes
     */
    private function branche(Builder $demandes, string $source, string $filtre, string|int $rang, string $depuis = 'created_at', string $pause = 'false'): Requete
    {
        return $demandes->toBase()->selectRaw("'{$source}'::text as source, id::text as id, ({$filtre})::text as filtre, ({$rang})::int as rang, ({$pause}) as pause, ({$depuis})::timestamptz as depuis");
    }
}
