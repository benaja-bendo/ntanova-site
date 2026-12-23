<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Rubriques\ContenuRubrique;
use App\Console\Commands\ConstaterPublications;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class HistoriqueController extends Controller
{
    public const PAR_PAGE = 25;

    public function index(Request $request): View
    {
        $acteur = $request->user();
        abort_unless($acteur->peutEnInterne('relire') || $acteur->peutEnInterne('publier'), 403);

        $champs = $request->validate([
            'site' => ['nullable', 'uuid'],
            'circuit' => ['nullable', 'in:rubriques,formations,horaires,accords,premiere'],
            'statut' => ['nullable', 'string', 'max:30'],
            'urgent' => ['nullable', 'boolean'],
            'origine' => ['nullable', 'in:ecole,ntanova'],
            'depuis' => ['nullable', 'date_format:Y-m-d'],
            'jusqua' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $siteId = $champs['site'] ?? '';
        $circuit = $champs['circuit'] ?? '';
        $statut = $champs['statut'] ?? '';
        $urgentSeulement = (bool) ($champs['urgent'] ?? false);
        $origine = $champs['origine'] ?? '';
        $depuis = $champs['depuis'] ?? '';
        $jusqua = $champs['jusqua'] ?? '';

        $filtrerStatut = static function (QueryBuilder $query, string $statut, string $type): void {
            if ($statut === '') {
                return;
            }
            if ($statut === 'a_verifier') {
                $valeurs = match ($type) {
                    'accords' => ['diffuse', 'echec'],
                    'premiere' => ['publiee', 'echec'],
                    default => ['diffusee', 'echec'],
                };
                $query->whereIn('status', $valeurs);

                return;
            }
            if ($type === 'accords') {
                if ($statut === 'diffusee') {
                    $query->where('status', 'diffuse');

                    return;
                }
                if ($statut === 'constatee') {
                    $query->where('status', 'constate');

                    return;
                }
            }
            if ($type === 'premiere' && $statut === 'diffusee') {
                $query->where('status', 'publiee');

                return;
            }
            $query->where('status', $statut);
        };

        $filtrerActif = static function (QueryBuilder $query, string $table) use ($siteId): void {
            if ($siteId !== '') {
                $query->where($table.'.campus_id', $siteId);

                return;
            }
            $query->whereExists(function (QueryBuilder $sub) use ($table): void {
                $sub->selectRaw('1')
                    ->from('campuses')
                    ->join('institutions', 'institutions.id', '=', 'campuses.institution_id')
                    ->whereColumn('campuses.id', $table.'.campus_id')
                    ->whereNull('campuses.deleted_at')
                    ->where('campuses.private_status', 'ouvert')
                    ->where('campuses.publication', '!=', 'retiree')
                    ->whereNull('institutions.deleted_at');
            });
        };

        $branches = [];

        if ($circuit === '' || $circuit === 'rubriques') {
            $q = DB::table('campus_section_proposals')
                ->selectRaw("'rubriques'::text as source, id, updated_at");
            $filtrerActif($q, 'campus_section_proposals');
            $filtrerStatut($q, $statut, 'rubriques');
            if ($urgentSeulement) {
                $q->where('urgent', true);
            }
            if ($origine === 'ecole') {
                $q->whereNotNull('membership_id');
            } elseif ($origine === 'ntanova') {
                $q->whereNull('membership_id');
            }
            if ($depuis !== '') {
                $q->whereDate('created_at', '>=', $depuis);
            }
            if ($jusqua !== '') {
                $q->whereDate('created_at', '<=', $jusqua);
            }
            $branches[] = $q;
        }

        if (! $urgentSeulement && ($circuit === '' || $circuit === 'formations')) {
            $q = DB::table('program_proposals')
                ->selectRaw("'formations'::text as source, id, updated_at");
            $filtrerActif($q, 'program_proposals');
            $filtrerStatut($q, $statut, 'formations');
            if ($origine === 'ecole') {
                $q->whereNotNull('membership_id');
            } elseif ($origine === 'ntanova') {
                $q->whereNull('membership_id');
            }
            if ($depuis !== '') {
                $q->whereDate('created_at', '>=', $depuis);
            }
            if ($jusqua !== '') {
                $q->whereDate('created_at', '<=', $jusqua);
            }
            $branches[] = $q;
        }

        if (! $urgentSeulement && ($circuit === '' || $circuit === 'horaires') && $origine !== 'ntanova') {
            $q = DB::table('page_proposals')
                ->selectRaw("'horaires'::text as source, id, updated_at");
            $filtrerActif($q, 'page_proposals');
            $filtrerStatut($q, $statut, 'horaires');
            if ($depuis !== '') {
                $q->whereDate('created_at', '>=', $depuis);
            }
            if ($jusqua !== '') {
                $q->whereDate('created_at', '<=', $jusqua);
            }
            $branches[] = $q;
        }

        if (! $urgentSeulement && ($circuit === '' || $circuit === 'accords') && $origine !== 'ntanova') {
            $q = DB::table('publication_agreements')
                ->selectRaw("'accords'::text as source, id, updated_at");
            $filtrerActif($q, 'publication_agreements');
            $filtrerStatut($q, $statut, 'accords');
            if ($depuis !== '') {
                $q->whereDate('created_at', '>=', $depuis);
            }
            if ($jusqua !== '') {
                $q->whereDate('created_at', '<=', $jusqua);
            }
            $branches[] = $q;
        }

        if (! $urgentSeulement && ($circuit === '' || $circuit === 'premiere') && $origine !== 'ecole') {
            $q = DB::table('campus_publication_proposals')
                ->selectRaw("'premiere'::text as source, id, updated_at");
            $filtrerActif($q, 'campus_publication_proposals');
            $filtrerStatut($q, $statut, 'premiere');
            if ($depuis !== '') {
                $q->whereDate('created_at', '>=', $depuis);
            }
            if ($jusqua !== '') {
                $q->whereDate('created_at', '<=', $jusqua);
            }
            $branches[] = $q;
        }

        if ($branches === []) {
            $page = new LengthAwarePaginator([], 0, self::PAR_PAGE, 1, ['path' => $request->url(), 'query' => $request->query()]);
        } else {
            $union = array_shift($branches);
            foreach ($branches as $b) {
                $union->unionAll($b);
            }
            $page = DB::query()
                ->fromSub($union, 'historique_union')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->paginate(self::PAR_PAGE)
                ->withQueryString();
        }

        $idsParSource = collect($page->items())->groupBy('source')->map(fn ($g) => $g->pluck('id')->all());
        $indexes = [];

        if ($idsParSource->has('rubriques')) {
            foreach (CampusSectionProposal::query()->with('campus.institution')->whereIn('id', $idsParSource['rubriques'])->get() as $item) {
                $indexes['rubriques:'.$item->id] = [
                    'source' => 'rubriques',
                    'id' => $item->id,
                    'date' => $item->updated_at,
                    'circuit' => 'Rubrique · '.(CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section),
                    'site' => $item->campus,
                    'origine' => $item->membership_id ? 'École' : ($item->founder_exception ? 'Fondateur (D1)' : 'NTanova'),
                    'auteur_id' => $item->author_id,
                    'decideur_id' => $item->decided_by,
                    'resume' => ContenuRubrique::resume($item),
                    'statut' => CampusSectionProposal::ETATS[$item->status] ?? $item->status,
                    'statut_brut' => $item->status,
                    'urgent' => (bool) $item->urgent,
                    'constate_le' => $item->observed_at,
                    'erreur_constat' => $item->last_check_error,
                    'url_corriger' => $item->campus && array_key_exists($item->section, CampusSectionProposal::RUBRIQUES)
                        ? route('admin.rubriques.site', [$item->campus, $item->section])
                        : null,
                    'url_constater' => null,
                ];
            }
        }

        if ($idsParSource->has('formations')) {
            foreach (ProgramProposal::query()->with('campus.institution')->whereIn('id', $idsParSource['formations'])->get() as $item) {
                $indexes['formations:'.$item->id] = [
                    'source' => 'formations',
                    'id' => $item->id,
                    'date' => $item->updated_at,
                    'circuit' => 'Formations',
                    'site' => $item->campus,
                    'origine' => $item->membership_id ? 'École' : 'NTanova',
                    'auteur_id' => $item->author_id,
                    'decideur_id' => $item->decided_by,
                    'resume' => (ProgramProposal::OPERATIONS[$item->operation] ?? $item->operation)
                        .(isset($item->payload['apres']['title']) ? ' : '.$item->payload['apres']['title'] : ''),
                    'statut' => ProgramProposal::ETATS[$item->status] ?? $item->status,
                    'statut_brut' => $item->status,
                    'urgent' => false,
                    'constate_le' => $item->observed_at,
                    'erreur_constat' => null,
                    'url_corriger' => $item->campus ? route('admin.formations.site', $item->campus) : null,
                    'url_constater' => null,
                ];
            }
        }

        if ($idsParSource->has('horaires')) {
            foreach (PageProposal::query()->with('campus.institution')->whereIn('id', $idsParSource['horaires'])->get() as $item) {
                $indexes['horaires:'.$item->id] = [
                    'source' => 'horaires',
                    'id' => $item->id,
                    'date' => $item->updated_at,
                    'circuit' => 'Horaires',
                    'site' => $item->campus,
                    'origine' => 'École',
                    'auteur_id' => $item->author_id,
                    'decideur_id' => $item->decided_by,
                    'resume' => PageProposal::libelle($item->shifts),
                    'statut' => PageProposal::ETATS[$item->status] ?? $item->status,
                    'statut_brut' => $item->status,
                    'urgent' => false,
                    'constate_le' => $item->status === 'constatee' ? $item->updated_at : null,
                    'erreur_constat' => null,
                    'url_corriger' => $acteur->peutEnInterne('publier') && ! in_array($item->status, PageProposal::EN_COURS, true) ? route('admin.publication.index') : route('admin.relecture'),
                    'url_constater' => null,
                ];
            }
        }

        if ($idsParSource->has('accords')) {
            foreach (PublicationAgreement::query()->with('campus.institution')->whereIn('id', $idsParSource['accords'])->get() as $item) {
                $indexes['accords:'.$item->id] = [
                    'source' => 'accords',
                    'id' => $item->id,
                    'date' => $item->updated_at,
                    'circuit' => 'Accord · '.$item->section->titre(),
                    'site' => $item->campus,
                    'origine' => 'École',
                    'auteur_id' => $item->author_id,
                    'decideur_id' => $item->verified_by,
                    'resume' => implode(' · ', $item->lignes()),
                    'statut' => PublicationAgreement::LIBELLES[$item->status] ?? $item->status,
                    'statut_brut' => $item->status,
                    'urgent' => false,
                    'constate_le' => $item->observed_at,
                    'erreur_constat' => null,
                    'url_corriger' => ($acteur->peutEnInterne('decider') || $acteur->peutEnInterne('publier')) ? route('admin.accords') : null,
                    'url_constater' => null,
                ];
            }
        }

        if ($idsParSource->has('premiere')) {
            foreach (CampusPublicationProposal::query()->with('campus.institution')->whereIn('id', $idsParSource['premiere'])->get() as $item) {
                $indexes['premiere:'.$item->id] = [
                    'source' => 'premiere',
                    'id' => $item->id,
                    'date' => $item->updated_at,
                    'circuit' => 'Première publication',
                    'site' => $item->campus,
                    'origine' => $item->founder_exception ? 'Fondateur (D1)' : 'NTanova',
                    'auteur_id' => $item->author_id,
                    'decideur_id' => $item->decided_by,
                    'resume' => $item->source_label.' ('.$item->scope_note.')',
                    'statut' => CampusPublicationProposal::ETATS[$item->status] ?? $item->status,
                    'statut_brut' => $item->status,
                    'urgent' => false,
                    'constate_le' => $item->observed_at,
                    'erreur_constat' => $item->last_check_error,
                    'url_corriger' => ($item->campus && $acteur->peutEnInterne('relire')) ? route('admin.catalogue.publier.voir', $item->campus) : null,
                    'url_constater' => ($item->campus
                        && in_array($item->status, CampusPublicationProposal::A_VERIFIER, true)
                        && ConstaterPublications::origineAutorisee(rtrim((string) config('app.url'), '/')))
                        ? route('admin.catalogue.publier.constater', [$item->campus, $item])
                        : null,
                ];
            }
        }

        $entreesOrdonnees = collect($page->items())
            ->map(fn (object $ligne): ?array => $indexes[$ligne->source.':'.$ligne->id] ?? null)
            ->filter()
            ->values();

        $entrees = new LengthAwarePaginator(
            $entreesOrdonnees,
            $page->total(),
            $page->perPage(),
            $page->currentPage(),
            ['path' => $request->url(), 'query' => $request->query()],
        );

        $acteursIds = $entreesOrdonnees->pluck('auteur_id')->merge($entreesOrdonnees->pluck('decideur_id'))->filter()->unique()->values();
        $acteurs = User::query()->whereIn('id', $acteursIds)->pluck('name', 'id');

        $siteFiltre = $siteId !== '' ? Campus::query()->with('institution:id,name')->find($siteId) : null;

        return view('admin.historique', [
            'entrees' => $entrees,
            'acteurs' => $acteurs,
            'siteFiltre' => $siteFiltre,
            'filtres' => [
                'siteId' => $siteId,
                'circuit' => $circuit,
                'statut' => $statut,
                'urgent' => $urgentSeulement,
                'origine' => $origine,
                'depuis' => $depuis,
                'jusqua' => $jusqua,
            ],
        ]);
    }
}
