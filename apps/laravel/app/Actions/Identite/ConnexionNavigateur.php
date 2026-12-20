<?php

namespace App\Actions\Identite;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Le navigateur possède une connexion et jusqu'à trois sessions serveur indépendantes. */
final class ConnexionNavigateur
{
    public function identifier(Login $evenement): void
    {
        if (! config('espaces.hotes') || request()->getHost() !== config('espaces.hotes.site')
            || $evenement->guard !== 'web' || ! $evenement->user instanceof User) {
            return;
        }
        $this->fermer(session('connexion.id'));
        $this->lier(request(), $this->ouvrir($evenement->user));
    }

    public function quitter(Logout $evenement): void
    {
        if (config('espaces.hotes') && $evenement->guard === 'web') {
            $this->fermer(session('connexion.id'));
        }
    }

    public function lier(Request $requete, string $connexion): void
    {
        $requete->session()->put('connexion', ['id' => $connexion, 'hote' => $requete->getHost()]);
        if ($requete->getHost() === config('espaces.hotes.relais')) {
            Cache::put('collecte-ouverte:'.$connexion, true, now()->addMinutes(config('session.lifetime')));
        }
    }

    public static function referenceCollecte(string $connexion): string
    {
        return hash('sha256', 'fermeture:'.$connexion);
    }

    /** L'avis ne donne aucun accès. Ni la session ni sa référence ne figurent dans l'adresse. */
    public function avisDeFermeture(string $connexion): ?string
    {
        if (! Cache::pull('collecte-ouverte:'.$connexion)) {
            return null;
        }

        $avis = (string) Str::uuid();
        Cache::put('collecte-fermee:'.$avis, self::referenceCollecte($connexion), now()->addMinutes(2));

        return $avis;
    }

    public function referenceFermee(string $avis): ?string
    {
        return Cache::get('collecte-fermee:'.$avis);
    }

    public function ouvrir(User $compte): string
    {
        $id = (string) Str::uuid();
        DB::table('browser_connections')->insert([
            'id' => $id,
            'user_id' => $compte->getKey(),
            'auth_version' => $compte->authVersion(),
            'expires_at' => now()->addMinutes(config('session.lifetime')),
            'created_at' => now(),
        ]);

        return $id;
    }

    public function valide(User $compte, ?string $id): bool
    {
        return $id !== null && DB::table('browser_connections')->where('id', $id)
            ->where('user_id', $compte->getKey())->whereNull('revoked_at')
            ->where('expires_at', '>', now())->where('auth_version', $compte->authVersion())->exists();
    }

    public function fermer(?string $id): void
    {
        if ($id !== null) {
            DB::table('browser_connections')->where('id', $id)->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }
    }

    public function actualiser(string $id, User $compte, string $ancienneVersion): void
    {
        DB::table('browser_connections')->where('id', $id)->where('user_id', $compte->getKey())
            ->whereNull('revoked_at')->where('auth_version', $ancienneVersion)
            ->update(['auth_version' => $compte->authVersion()]);
    }
}
