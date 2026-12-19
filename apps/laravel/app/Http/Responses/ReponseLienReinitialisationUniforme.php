<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

/**
 * Remplace la réponse d’échec de Fortify : adresse inconnue ou demande trop rapprochée,
 * la personne lit exactement le message d’une demande réussie, pour que la page
 * ne dise jamais si une adresse a un compte.
 */
class ReponseLienReinitialisationUniforme implements FailedPasswordResetLinkRequestResponse
{
    public function __construct(protected string $status) {}

    public function toResponse($request)
    {
        return (new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT))->toResponse($request);
    }
}
