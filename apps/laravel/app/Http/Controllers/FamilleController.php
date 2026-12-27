<?php

namespace App\Http\Controllers;

use App\Actions\Scolarite\ClassesDeLInscription;
use App\Actions\Scolarite\InformationsFamille;
use App\Models\AcademicDocument;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FamilleController extends Controller
{
    public function enfant(Request $request, string $lien, InformationsFamille $service, ClassesDeLInscription $classes): View
    {
        $actif = $service->lien($request->user(), $lien);

        return view('famille.enfant', ['lien' => $actif, 'avis' => $service->avis($actif), 'changement' => $classes->dernierChangement(collect([$actif->enrollment_id]))->first()]);
    }

    public function avis(Request $request, string $lien, string $type, string $element, InformationsFamille $service): View|Response
    {
        $actif = $service->lien($request->user(), $lien);
        $ressource = $service->lire($actif, $type, $element);
        if ($ressource instanceof AcademicDocument) {
            return $ressource->telecharger($request->user(), 'famille');
        }

        return view('famille.avis', ['lien' => $actif, 'type' => $type, 'element' => $ressource]);
    }
}
