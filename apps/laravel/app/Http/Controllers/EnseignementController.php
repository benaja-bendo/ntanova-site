<?php

namespace App\Http\Controllers;

use App\Actions\Scolarite\AffecterProfesseur;
use App\Actions\Scolarite\CadreDuCours;
use App\Actions\Scolarite\FaireAppel;
use App\Actions\Scolarite\ResultatsDuCours;
use App\Models\AttendanceRecord;
use App\Models\TeachingAssignment;
use App\Support\Enseignement;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class EnseignementController extends Controller
{
    /** Une classe entière tient sur un écran. Au-delà, la liste continue sur une autre page, et l'écran le dit. */
    private const CLASSE_MAX = 200;

    public function index(Request $request, CadreDuCours $cadre): View
    {
        $affectations = TeachingAssignment::query()->where('user_id', $request->user()->id)
            ->whereHas('groupe.campus.institution')->with(['groupe.campus.institution', 'mandat'])
            ->orderByRaw('case when revoked_at is not null or ends_at <= now() then 1 else 0 end')->orderByDesc('id')->paginate(10);
        $aPointer = [];
        foreach ($affectations as $cours) {
            if ($cours->permet('appel') && $cours->ouvert()) {
                $aPointer[$cours->id] = $cadre->aPointer($cours, $request->user());
            }
        }

        return view('enseignement.index', compact('affectations', 'aPointer'));
    }

    public function repondre(Request $request, string $cours, AffecterProfesseur $action): RedirectResponse
    {
        $champs = $request->validate(['revision' => 'required|integer|min:1', 'geste' => 'required|in:accepter,retirer',
            'confirmation' => 'accepted_if:geste,retirer']);
        $action->repondre($request->user(), $cours, $champs['geste'], (int) $champs['revision']);

        return to_route('enseignement.index')->with('status', $champs['geste'] === 'accepter' ? 'Cours accepté.' : 'Vous ne donnez plus ce cours.');
    }

    public function cours(Request $request, string $cours, CadreDuCours $cadre, ResultatsDuCours $resultats): View
    {
        $choix = TeachingAssignment::query()->where('user_id', $request->user()->id)->enCours()->with('groupe.campus.institution')->findOrFail($cours);
        $liste = $cadre->liste($choix, $request->user())->with('dossier')->orderBy('id')->paginate(self::CLASSE_MAX);
        $jour = now('Africa/Brazzaville')->toDateString();
        $appels = $choix->permet('appel') ? AttendanceRecord::query()->whereIn('enrollment_id', $liste->pluck('id'))->where('academic_group_id', $choix->academic_group_id)->where('subject', $choix->subject)
            ->where('lesson_on', $jour)->get()->keyBy('enrollment_id') : collect();

        $lecteurs = $choix->permet('publier') ? $resultats->lecteurs($liste->pluck('id')) : collect();
        $secondProfesseur = $choix->aUnSecondProfesseur();

        $restent = $choix->permet('appel') ? $cadre->aPointer($choix, $request->user()) : 0;

        $retraits = $resultats->retraits($choix, $liste->pluck('id'));

        return view('enseignement.cours', ['cours' => $choix, 'resultats' => $resultats->pourLeProfesseur($choix, $liste->pluck('id')), ...compact('liste', 'jour', 'appels', 'lecteurs', 'secondProfesseur', 'restent', 'retraits')]);
    }

    public function appel(Request $request, string $cours, FaireAppel $action, CadreDuCours $cadre): RedirectResponse
    {
        $champs = $request->validate(['jour' => 'required|date_format:Y-m-d', 'presents' => 'required|array|max:'.self::CLASSE_MAX, 'presents.*' => 'required|boolean'],
            ['presents.required' => 'Choisissez « Présent » ou « Absent » pour au moins un élève.']);
        abort_unless(Arr::every($champs['presents'], fn (mixed $present, int|string $id): bool => Str::isUuid($id)), 404);
        $presents = array_map(fn (mixed $present): bool => (bool) $present, $champs['presents']);
        $action->groupe($request->user(), $cours, $champs['jour'], $presents);
        $la = count(array_filter($presents));
        $restent = $cadre->aPointer(TeachingAssignment::query()->findOrFail($cours), $request->user());

        return back()->with('status', 'Appel enregistré : '.Enseignement::nombre($la, 'présent', 'présents').', '.Enseignement::nombre(count($presents) - $la, 'absent', 'absents').'. '
            .CadreDuCours::direRestent($restent));
    }
}
