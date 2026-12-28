<?php

namespace App\Http\Controllers\Editorial;

use App\Support\ExempleFictif;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class DirectionController
{
    public function index(): View
    {
        return view('editorial.directions', ['exemple' => ExempleFictif::ecole()]);
    }

    /** Le navigateur conserve l'ancre de l'ancien lien. */
    public function outils(): RedirectResponse
    {
        return redirect()->to(route('directions').'/', 301);
    }
}
