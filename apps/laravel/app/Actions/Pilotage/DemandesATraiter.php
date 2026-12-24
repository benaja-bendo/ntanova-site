<?php

namespace App\Actions\Pilotage;

use App\Enums\Role;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as Requete;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Ce qui attend NTanova aujourd'hui : chaque demande une seule fois, sous un seul filtre, selon les droits de la personne.
 * Ce qui attend l'école, un relais ou le contrôle automatique n'est pas ici. Le nombre et la liste sortent du même calcul.
 */
final class DemandesATraiter
{
    public const FILTRES = ['relire' => 'À relire', 'publier' => 'À publier', 'verifier' => 'À vérifier', 'messages' => 'Messages'];

    public const RIEN = ['relire' => 'Rien à relire', 'publier' => 'Rien à publier', 'verifier' => 'Rien à vérifier', 'messages' => 'Aucun message'];

    /** L'état d'une demande qui n'en a pas de plus précis. */
    public const ETATS = ['relire' => 'À relire', 'publier' => 'À publier', 'verifier' => 'À vérifier', 'messages' => 'À lire'];

    public const PAR_PAGE = 20;

    /** Ce qu'une adresse peut désigner : une source, puis un identifiant. */
    public const CLE = '/^[a-z]{4,20}\.[0-9A-Za-z-]{8,40}$/D';

    /** L'ordre de la journée : les retraits, les corrections, les relevés, les accès, les messages. */
    private const RETRAIT = 0;

    private const CORRECTION = 1;

    private const RELEVE = 2;

    private const ACCES = 3;

    private const MESSAGE = 4;

    public function __construct(private LignesATraiter $lignes) {}

    /**
     * @param  key-of<self::FILTRES>|null  $filtre
     * @param  list<string>  $gestes
     * @return array{nombres: array<string,int>, lignes: LengthAwarePaginator<int,LigneATraiter>, premierRetrait: ?string}
     */
    public function lire(User $acteur, array $gestes, ?string $filtre = null, int $page = 1): array
    {
        $file = $this->file($gestes, $this->messages($acteur));
        $nombres = array_fill_keys(array_keys(self::FILTRES), 0);
        foreach (DB::query()->fromSub($file, 'file')->selectRaw('filtre, count(*) as nombre')->groupBy('filtre')->get() as $compte) {
            $nombres[(string) $compte->filtre] = (int) $compte->nombre;
        }
        $total = $filtre === null ? array_sum($nombres) : $nombres[$filtre];
        // La dernière demande d'une page vient d'être décidée : la page d'avant, pas une page vide.
        $page = max(1, min($page, (int) ceil($total / self::PAR_PAGE)));
        $ordonnee = fn (): Requete => DB::query()->fromSub($file, 'file')->orderBy('rang')->orderBy('pause')->orderBy('depuis')->orderBy('id');
        $lignes = $ordonnee()->when($filtre, fn (Requete $q) => $q->where('filtre', $filtre))->forPage($page, self::PAR_PAGE)->get();
        $premier = $ordonnee()->where('rang', self::RETRAIT)->first();

        return [
            'nombres' => ['tout' => array_sum($nombres)] + $nombres,
            'lignes' => new LengthAwarePaginator($this->lignes->charger($lignes, $acteur, $gestes), $total, self::PAR_PAGE, $page, [
                'path' => route('admin'), 'query' => array_filter(['filtre' => $filtre]),
            ]),
            'premierRetrait' => $premier === null ? null : $premier->source.'.'.$premier->id,
        ];
    }

    /**
     * Une demande de cette file, sur cette page ou une autre ; rien si elle n'attend plus, ou si cette personne ne peut pas l'ouvrir.
     *
     * @param  list<string>  $gestes
     */
    public function trouver(User $acteur, array $gestes, string $cle): ?LigneATraiter
    {
        [$source, $id] = explode('.', $cle, 2);
        $trouvee = DB::query()->fromSub($this->file($gestes, $this->messages($acteur)), 'file')->where('source', $source)->where('id', $id)->get();

        return $this->lignes->charger($trouvee, $acteur, $gestes)[0] ?? null;
    }

    private function messages(User $acteur): bool
    {
        return $acteur->hasAnyRole([Role::Administrateur->value, Role::Fondateur->value]);
    }

    /**
     * Une seule requête pour toutes les sources, avec les mêmes conditions que les écrans où elles se décident.
     *
     * @param  list<string>  $gestes
     */
    private function file(array $gestes, bool $messages): Requete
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
        $branches = [
            $this->branche($ouPrecision(CampusSectionProposal::query(), $corrections)->whereIn('campus_id', $actif), 'rubriques',
                "case when urgent and status = 'envoyee' then 'verifier' else {$etat} end", 'case when urgent then '.self::RETRAIT.' else '.self::CORRECTION.' end'),
            // Une formation acceptée ne se publie que sur une page déjà en ligne : avant, il n'y a rien à faire.
            $this->branche($ouPrecision(ProgramProposal::query(), [...$corrections, ...$preparees])
                ->whereIn('campus_id', $actif)->where(fn (Builder $q) => $q->whereNotIn('status', ['acceptee', 'confirmee'])->orWhereIn('campus_id', $enLigne)), 'formations', $etat, self::CORRECTION),
            $this->branche(PageProposal::query()->whereIn('status', $corrections)->whereIn('campus_id', $actif), 'horaires', $etat, self::CORRECTION),
            $this->branche(PublicationAgreement::query()->whereIn('status', $visibles(['soumis' => $peut('decider'), 'verifie' => $peut('publier'), 'echec' => $peut('relire', 'publier')]))
                ->whereNotIn('id', PublicationAgreement::query()->aConfirmer()->where('status', 'verifie')->select('id'))->whereIn('campus_id', $actif), 'accords', $etat, self::CORRECTION),
            $this->branche(CampusPublicationProposal::query()->whereIn('status', $visibles(['preparee' => $peut('relire'), 'acceptee' => $peut('publier'), 'echec' => $peut('relire', 'publier')]))
                ->whereIn('campus_id', $actif), 'premiere', $etat, self::CORRECTION),
        ];
        if ($peut('decider')) {
            // « Vérifier encore » est un geste de NTanova : l'attente court depuis l'envoi, ou depuis la dernière réponse.
            $reponse = DB::table('activity_log')->selectRaw('max(created_at)')->whereColumn('subject_id', 'school_reports.id')
                ->where('subject_type', (new SchoolReport)->getMorphClass())->where('event', 'repondre');
            $branches[] = $this->branche(SchoolReport::query()->whereIn('status', ['soumis', 'examen']), 'releves', "'relire'", self::RELEVE,
                "case when status = 'examen' then coalesce(({$reponse->toRawSql()}), created_at) else updated_at end");
        }
        if ($peut('acces')) {
            $branches[] = $this->branche(RepresentationRequest::query()->where('status', 'envoyee'), 'representation', "'verifier'", self::ACCES);
            $branches[] = $this->branche(GovernanceCase::query()->whereNull('closed_at'), 'gouvernance', "'verifier'", self::ACCES, 'created_at');
            $branches[] = $this->branche(RelayApplication::query()->where('status', 'attente'), 'candidatures', "'verifier'", self::ACCES);
        }
        foreach (['assister' => 'assistance', 'acces' => 'acces'] as $geste => $file) {
            if ($peut($geste)) {
                $branches[] = $this->branche(AccessCase::query()->dansLaFile($file)->whereIn('status', AccessCase::OUVERTES), $file, "'verifier'", self::ACCES);
            }
        }
        if ($messages) {
            $branches[] = $this->branche(PublicRequest::query()->whereNull('closed_at')->whereNull('spam_since'), 'messages',
                "case when kind = 'retrait' then 'verifier' else 'messages' end", "case when kind = 'retrait' then ".self::RETRAIT.' else '.self::MESSAGE.' end', 'received_at', "state = 'en_attente'");
        }

        $union = array_shift($branches);
        foreach ($branches as $branche) {
            $union->unionAll($branche);
        }

        return $union;
    }

    /**
     * « pause » : NTanova l'a mise en attente. Elle reste dans son groupe, après les autres.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $demandes
     */
    private function branche(Builder $demandes, string $source, string $filtre, string|int $rang, string $depuis = 'updated_at', string $pause = 'false'): Requete
    {
        return $demandes->toBase()->selectRaw("'{$source}'::text as source, id::text as id, ({$filtre})::text as filtre, ({$rang})::int as rang, ({$pause}) as pause, ({$depuis})::timestamptz as depuis");
    }
}
