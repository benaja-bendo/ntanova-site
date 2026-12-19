<?php

namespace App\Http\Responses;

use App\Enums\StatutMandat;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * L'adresse d'un mandat suspendu, retiré ou échu reste introuvable, mais dit pourquoi à son seul titulaire.
 */
class ReponseMandatArrete
{
    public function __invoke(NotFoundHttpException $erreur, Request $request): ?Response
    {
        $id = $request->route('mandat') ?? $request->query('mandat');
        if (! $request->user() || $request->expectsJson() || ! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }
        $mandat = $request->user()->schoolMemberships()->find($id);
        if (! $mandat || ($mandat->status === StatutMandat::Actif && ! $mandat->ends_at?->isPast())) {
            return null;
        }
        $suspendu = $mandat->status === StatutMandat::Suspendu && ! $mandat->ends_at?->isPast();

        return response()->view('ecole.mandat-arrete', ['suspendu' => $suspendu], 404);
    }
}
