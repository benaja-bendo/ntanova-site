<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolOwnership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class MonCompteController extends Controller
{
    public function show(Request $request): View
    {
        $compte = $request->user();

        return view('mon-compte', [
            'ecoles' => Institution::query()
                ->where(fn ($q) => $q->whereHas('memberships', fn ($query) => $query->disponibles($compte))
                    ->orWhereHas('titres', fn ($t) => $t->enExercice()->where('user_id', $compte->id)))
                ->orderBy('name')->orderBy('id')->get(),
            'titresEnAttente' => SchoolOwnership::query()->where('user_id', $compte->id)->whereNull('accepted_at')->whereNull('revoked_at')
                ->whereHas('institution')->with(['institution', 'campus'])->get(),
            'administration' => $compte->peutEnInterne('entrer'),
            'relais' => $compte->hasRole(Role::Relais),
            'invitations' => $compte->hasVerifiedEmail()
                ? SchoolInvitation::query()->pending()->addressedTo($compte->email, $compte->id)->onActivePerimeter()
                    ->with(['institution', 'campus', 'fonction'])->orderBy('expires_at')->get()
                : collect(),
        ]);
    }
}
