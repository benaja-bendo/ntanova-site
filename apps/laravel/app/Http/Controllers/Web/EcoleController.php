<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Metier\Annuaire\CataloguePublic;
use Illuminate\Contracts\View\View;

final class EcoleController extends Controller
{
    public function __construct(private readonly CataloguePublic $catalogue) {}

    public function index(): View
    {
        return view('ecoles.index', ['fiches' => $this->catalogue->fiches()]);
    }

    public function show(string $slug, string $numero): View
    {
        $fiche = $this->catalogue->parNumero($numero);

        if ($fiche === null || $fiche->slug !== $slug) {
            abort(404);
        }

        return view('ecoles.show', ['fiche' => $fiche]);
    }
}
