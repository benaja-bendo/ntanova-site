<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Rubriques\CacherSurPhotoEnLigne;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Support\Acces\Relecture;
use App\Support\Demandes\Place;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Une photo que les familles voient déjà : y cacher une zone, après avoir regardé le résultat. */
final class PhotoEnLigneController extends Controller
{
    public function cacher(Request $request, Campus $site, string $media, CacherSurPhotoEnLigne $action): RedirectResponse
    {
        abort_unless(CacherSurPhotoEnLigne::permis($request->user()), 403);
        $champs = $request->validate(['empreinte' => 'required|string|size:64', 'zones' => 'required|string|max:2000']);
        $agir = fn () => $action->handle($request->user(), $site->id, $media, $champs['empreinte'], $champs['zones']);
        if ($page = Relecture::demander($request, $agir, fn () => $action->consequence($request->user(), $site->load('institution'), $action->photo($site, $media), $champs['zones']))) {
            return $page;
        }
        $agir();

        return redirect(Place::garder(route('admin.rubriques.site', [$site, 'photos'])))->with('status', 'C’est caché. L’ancienne image ne s’ouvre plus.');
    }

    /** Le résultat, montré avant de confirmer. Rien n'est enregistré. */
    public function apercu(Request $request, Campus $site, string $media, CacherSurPhotoEnLigne $action): Response
    {
        abort_unless(CacherSurPhotoEnLigne::permis($request->user()), 403);
        $champs = $request->validate(['zones' => 'required|string|max:2000']);

        return response($action->rendre($action->photo($site, $media), $champs['zones'])['image'], 200,
            ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
