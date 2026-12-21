<?php

namespace App\Http\Controllers\Editorial;

use App\Actions\Editorial\Couverture;
use Illuminate\View\View;

class DonneesController
{
    public function __invoke(Couverture $couverture): View
    {
        return view('editorial.donnees', $couverture->handle());
    }
}
