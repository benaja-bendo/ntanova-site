<?php

namespace App\Http\Controllers;

use App\Models\SchoolInvitation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class MonCompteController extends Controller
{
    public function show(Request $request): View
    {
        $compte = $request->user();

        return view('mon-compte', [
            'invitations' => $compte->hasVerifiedEmail()
                ? SchoolInvitation::query()->pending()->addressedTo($compte->email)->onActivePerimeter()
                    ->with(['institution', 'campus'])->orderBy('expires_at')->get()
                : collect(),
        ]);
    }
}
