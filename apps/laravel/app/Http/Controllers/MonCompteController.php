<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class MonCompteController extends Controller
{
    public function show(Request $request): View
    {
        $compte = $request->user();

        return view('mon-compte', [
            'ecoles' => Institution::query()
                ->whereHas('memberships', fn ($query) => $query->disponibles($compte))
                ->orderBy('name')->orderBy('id')->get(),
            'administration' => $compte->peutEnInterne('entrer'),
            'relais' => $compte->hasRole(Role::Relais),
            'invitations' => $compte->hasVerifiedEmail()
                ? SchoolInvitation::query()->pending()->addressedTo($compte->email, $compte->id)->onActivePerimeter()
                    ->with(['institution', 'campus'])->orderBy('expires_at')->get()
                : collect(),
        ]);
    }
}
