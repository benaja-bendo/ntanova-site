<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Navigation\MenuAdministration;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Une entrée du menu qui réunit plusieurs pages. Chaque page contrôle encore son propre droit. */
class GroupeController extends Controller
{
    public function __invoke(Request $request, string $groupe): View
    {
        if ($groupe === 'plus') {
            return view('admin.plus', ['gestion' => MenuAdministration::gestion($request, $request->user())]);
        }
        $page = MenuAdministration::groupe($request->user(), $groupe);
        abort_if($page === null, 403);

        return view('admin.groupe', $page);
    }
}
