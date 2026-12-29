<?php

namespace App\Http\Controllers;

use App\Actions\Trafic\ClicsFiche;
use App\Actions\Trafic\CompterTrafic;
use App\Actions\Trafic\ParcoursPublic;
use App\Models\Campus;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class MesureTraficController extends Controller
{
    public function __invoke(Request $request, CompterTrafic $compteur): Response
    {
        if (! in_array($request->header('Sec-Fetch-Site'), [null, 'same-origin'], true)) {
            return response()->noContent(403);
        }
        $evenement = $request->input('evenement');
        if ($evenement === 'parcours') {
            return response()->noContent(app(ParcoursPublic::class)->compter($request) ? 204 : 400);
        }
        $cible = $request->input('cible');
        $numero = $request->input('numero');
        $valide = match ($evenement) {
            'partage_fiche' => $cible === null,
            // Une fiche encore en cache peut envoyer un contact sans précision.
            'clic_contact' => $cible === null || (is_string($cible) && isset(ClicsFiche::CONTACTS[$cible])),
            'rubrique' => is_string($cible) && isset(ClicsFiche::RUBRIQUES[$cible]),
            default => false,
        };
        if (! $valide || ! is_string($numero) || preg_match('/^[1-9][0-9]{5}$/D', $numero) !== 1) {
            return response()->noContent(400);
        }

        $campusId = Campus::query()->publiques()->where('public_number', $numero)->value('id');
        if (is_string($campusId) && $campusId !== '') {
            $compteur->enregistrerInteraction($request, $evenement, $campusId, $cible);
        }

        return response()->noContent();
    }
}
