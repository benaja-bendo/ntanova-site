<?php

namespace App\Actions\Identite;

use App\Http\Middleware\ExigerAdministration;
use App\Models\User;
use App\Support\InterventionAdmin;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Le navigateur possède une connexion et jusqu'à trois sessions serveur indépendantes. */
final class ConnexionNavigateur
{
    public function identifier(Login $evenement): void
    {
        if ($evenement->guard !== 'web' || ! $evenement->user instanceof User) {
            return;
        }

        $compte = $evenement->user;
        $estInterne = $compte->peutEnInterne('entrer');

        if ($estInterne) {
            if ($evenement->remember) {
                Cookie::unqueue(Auth::guard('web')->getRecallerName());
            }
            if ($compte->getRememberToken() !== null) {
                $compte->forceFill(['remember_token' => null])->save();
            }
        }

        if (! config('espaces.hotes') || request()->getHost() !== config('espaces.hotes.site')) {
            return;
        }

        $resterConnecte = $evenement->remember && ! $estInterne;
        $this->fermer(session('connexion.id'));
        $this->lier(request(), $this->ouvrir($compte, $resterConnecte));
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
            $echeance = DB::table('browser_connections')->where('id', $connexion)->value('expires_at');
            $jusquA = is_string($echeance) ? Carbon::parse($echeance) : now()->addMinutes(config('session.lifetime'));
            Cache::put('collecte-ouverte:'.$connexion, true, $jusquA);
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

    public function ouvrir(User $compte, bool $resterConnecte = false): string
    {
        $id = (string) Str::uuid();
        DB::table('browser_connections')->insert([
            'id' => $id,
            'user_id' => $compte->getKey(),
            'auth_version' => $compte->authVersion(),
            'expires_at' => now()->addMinutes($this->dureeMinutes($compte, $resterConnecte)),
            'created_at' => now(),
        ]);

        return $id;
    }

    private function dureeMinutes(User $compte, bool $resterConnecte): int
    {
        $courte = max(1, (int) config('session.lifetime', 120));
        if ($compte->peutEnInterne('entrer')) {
            return min($courte, ExigerAdministration::dureeMinutes());
        }

        if ($resterConnecte) {
            return max($courte, (int) config('espaces.duree_session_longue', 43200));
        }

        return $courte;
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
            InterventionAdmin::oublierConnexion($id);
        }
    }

    public function actualiser(string $id, User $compte, string $ancienneVersion): void
    {
        DB::table('browser_connections')->where('id', $id)->where('user_id', $compte->getKey())
            ->whereNull('revoked_at')->where('auth_version', $ancienneVersion)
            ->update(['auth_version' => $compte->authVersion()]);
    }
}
