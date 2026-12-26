<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RelireAvantDAgir;
use App\Support\Acces\Consequence;
use App\Support\Acces\Relecture;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** La page que l'on lit avant de donner ou de retirer un accès. La quitter ne change rien. */
final class RelireController extends Controller
{
    public function __invoke(Request $request, string $cle): View|RedirectResponse
    {
        $lue = Relecture::lire($request, $cle);
        if ($lue === null || $lue['servie']) {
            return redirect($lue['retour'] ?? route('admin.groupe', 'acces'))->withErrors(['relecture' => RelireAvantDAgir::PERDUE]);
        }

        return view('admin.relire', ['cle' => $cle, 'lue' => $lue, 'consequence' => Consequence::depuis($lue['consequence'])]);
    }
}
