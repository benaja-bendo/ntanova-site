<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\ProfileInformationUpdatedResponse;

/** Une nouvelle adresse attend sa confirmation. La phrase est la même, que l'adresse soit libre ou déjà prise. */
class ReponseProfilMisAJour implements ProfileInformationUpdatedResponse
{
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 200);
        }

        return to_route('mon-compte.profil')->with('status', Str::lower($request->user()->email) === Str::lower(trim((string) $request->input('email', $request->user()->email)))
            ? 'Votre nom est à jour.'
            : 'Votre adresse n’a pas encore changé. Si la nouvelle peut servir, un courrier vient d’y partir : ouvrez son lien dans l’heure.');
    }
}
