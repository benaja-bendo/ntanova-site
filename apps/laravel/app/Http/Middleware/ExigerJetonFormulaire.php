<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/** Une ancienne page du même hôte peut appartenir à un autre compte sur un téléphone partagé. */
final class ExigerJetonFormulaire extends PreventRequestForgery
{
    protected function hasValidOrigin($request): bool
    {
        return ! config('espaces.hotes') && parent::hasValidOrigin($request);
    }

    public function shouldAddXsrfTokenCookie(): bool
    {
        return ! config('espaces.hotes') && parent::shouldAddXsrfTokenCookie();
    }
}
