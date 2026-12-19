<?php

namespace App\Http\Controllers;

use App\Actions\Scolarite\AccesScolaires;
use App\Enums\StatutMandat;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolOwnership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class MonCompteController extends Controller
{
    public function show(Request $request, AccesScolaires $scolarite): View
    {
        $compte = $request->user();

        $ecolesScolaires = $scolarite->contextes($compte)->pluck('ecole');

        return view('mon-compte', [
            'ecoles' => Institution::query()
                ->where(fn ($q) => $q->whereHas('memberships', fn ($query) => $query->disponibles($compte))
                    ->orWhereIn('id', $ecolesScolaires)->orWhereHas('titres', fn ($t) => $t->enExercice()->where('user_id', $compte->id)))
                ->with(['campuses' => fn ($q) => $q->publiques()->orderBy('public_number')
                    ->select('institution_id', 'label', 'public_number', 'public_slug', 'city')])
                ->orderBy('name')->orderBy('id')->get(),
            'titresEnAttente' => SchoolOwnership::query()->where('user_id', $compte->id)->whereNull('accepted_at')->whereNull('revoked_at')
                ->whereHas('institution')->with(['institution', 'campus'])->get(),
            'fonctionSuspendue' => $compte->schoolMemberships()->enCours()
                ->where('status', StatutMandat::Suspendu)->whereHas('institution', fn ($q) => $q->withoutTrashed())->exists(),
            'administration' => $compte->peutEnInterne('entrer'),
            'relais' => $compte->estRelais(),
            'invitations' => $compte->hasVerifiedEmail()
                ? SchoolInvitation::query()->encoreOffertes()->addressedTo($compte->email, $compte->id)
                    ->with(['institution', 'campus', 'fonction'])->orderBy('expires_at')->get()
                : collect(),
        ]);
    }
}
