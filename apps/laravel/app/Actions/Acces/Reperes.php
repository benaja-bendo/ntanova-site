<?php

namespace App\Actions\Acces;

use App\Models\Campus;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Support\Str;

/** Les mots qui désignent la personne et l'école, les mêmes sur chaque page qui donne ou retire un accès. */
trait Reperes
{
    private function compte(string $email): ?User
    {
        return User::query()->whereNotNull('email_verified_at')->whereRaw('lower(email) = ?', [Str::lower(trim($email))])->first();
    }

    /** Deux personnes portent parfois le même nom : l'adresse tranche. */
    private function personne(?User $compte, ?string $email = null): string
    {
        return $compte ? $compte->name.' · '.$compte->email : Str::lower(trim((string) $email)).' · aucun compte confirmé à cette adresse';
    }

    private function lieu(Institution $ecole, ?Campus $site): string
    {
        return $site ? $ecole->name.' · '.$site->nomEtVille() : $ecole->nomEtLieux().' · toute l’école';
    }
}
