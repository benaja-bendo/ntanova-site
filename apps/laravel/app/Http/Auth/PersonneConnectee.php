<?php

declare(strict_types=1);

namespace App\Http\Auth;

use App\Metier\Acces\Identite;
use Illuminate\Contracts\Auth\Access\Authorizable as PeutEtreAutorisee;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\Access\Authorizable;

/**
 * L'adaptateur Laravel de la personne connectée : ce que rendent Auth::user() et $request->user(), et ce que les Gates
 * et les Policies reçoivent. Il enveloppe l'identité du métier (`Identite`, indépendante du framework) sans rien y
 * ajouter : ni mot de passe, ni jeton « se souvenir de moi », ni rôle. Les droits se relisent dans la base.
 */
final readonly class PersonneConnectee implements Authenticatable, PeutEtreAutorisee
{
    use Authorizable;

    public function __construct(public Identite $identite) {}

    public function getAuthIdentifierName(): string
    {
        return 'compte';
    }

    public function getAuthIdentifier(): string
    {
        return $this->identite->compte;
    }

    /** Les mots de passe restent chez Supabase Auth. */
    public function getAuthPasswordName(): string
    {
        return 'mot_de_passe';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    /** Pas de « se souvenir de moi » : la durée de la session est celle du jeton de renouvellement de Supabase Auth. */
    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}
