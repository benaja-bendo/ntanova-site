<?php

namespace App\Http\Controllers;

use App\Actions\Trafic\CompterTrafic;
use App\Enums\MesureTrafic;
use App\Models\Campus;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Récepteur léger sans cookie pour les partages et clics de contact sur une page d'école publiée. */
final class MesureTraficController extends Controller
{
    public function __invoke(Request $request, CompterTrafic $compteur): Response
    {
        $evenement = match ($request->input('evenement')) {
            MesureTrafic::PartageFiche->value => MesureTrafic::PartageFiche,
            MesureTrafic::ClicContact->value => MesureTrafic::ClicContact,
            default => null,
        };
        $numero = $request->input('numero');
        if ($evenement === null || ! is_string($numero) || preg_match('/^[1-9][0-9]{5}$/D', $numero) !== 1) {
            return response()->noContent(400);
        }

        $campusId = Campus::query()->publiques()->where('public_number', $numero)->value('id');
        if (is_string($campusId) && $campusId !== '') {
            $compteur->enregistrerInteraction($request, $evenement, $campusId);
        }

        return response()->noContent();
    }
}
