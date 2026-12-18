<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Metier\Acces\Identite;
use App\Metier\Acces\RelectureDesAcces;
use Illuminate\View\View;

/** Ce que la base dit des accès de la personne connectée : un constat en lecture, pour la recette des comptes. */
final class AccesController extends Controller
{
    public function __invoke(Identite $identite, RelectureDesAcces $acces): View
    {
        return view('compte.acces', ['identite' => $identite, 'acces' => $acces->pour($identite)]);
    }
}
