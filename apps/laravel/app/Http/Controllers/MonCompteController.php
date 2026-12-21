<?php

namespace App\Http\Controllers;

use App\Actions\Ecoles\AccesEcoles;
use App\Enums\StatutMandat;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolOwnership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class MonCompteController extends Controller
{
    public function show(Request $request, AccesEcoles $acces): View
    {
        $compte = $request->user();

        return view('mon-compte', [
            'ecoles' => $acces->etablissements($acces->fonctions($compte), pagesPubliques: true),
            'titresEnAttente' => SchoolOwnership::query()->where('user_id', $compte->id)->whereNull('accepted_at')->whereNull('revoked_at')
                ->whereHas('institution')->with(['institution', 'campus'])->get(),
            'fonctionSuspendue' => $compte->schoolMemberships()->enCours()
                ->where('status', StatutMandat::Suspendu)->whereHas('institution', fn ($q) => $q->withoutTrashed())->exists(),
            'reponses' => SchoolEnquiry::query()->parAuteur($compte)->whereNotNull('answered_at')->whereNull('withdrawn_at')->whereNull('closed_at')->count(),
            'administration' => $compte->peutEnInterne('entrer'),
            'relais' => $compte->estRelais(),
            'invitations' => $compte->hasVerifiedEmail()
                ? SchoolInvitation::query()->encoreOffertes()->addressedTo($compte->email, $compte->id)
                    ->with(['institution', 'campus', 'fonction'])->orderBy('expires_at')->get()
                : collect(),
        ]);
    }
}
