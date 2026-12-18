<?php

declare(strict_types=1);

namespace App\Http\Auth;

use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\ProfilAbsent;
use App\Metier\Acces\SessionFermee;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;
use InvalidArgumentException;
use WeakMap;

/**
 * Le garde `web` (pilote `supabase`, config/auth.php) : l'authentification native de Laravel, avec Supabase Auth comme
 * seul fournisseur d'identité. Documentation : https://laravel.com/docs/13.x/authentication#adding-custom-guards
 *
 * Une fois par requête, au premier Auth::check(), Auth::user(), $request->user(), @auth, @can ou Gate : le jeton gardé
 * dans la session est renouvelé s'il expire dans la minute, puis le service d'identité confirme que la session vit encore
 * (déconnexion ailleurs, compte supprimé) et relit le profil. Le résultat, personne ou visiteur, est retenu pour cette
 * requête seulement (une table faible indexée par l'objet requête) : les appels suivants ne coûtent rien, et une requête
 * suivante, même dans le même processus, recommence (aucune identité ne passe d'une requête à l'autre).
 *
 * Une session refusée par le service d'identité est fermée, avec un message pour la page de connexion. Une panne du
 * service (`ServiceDIdentiteIndisponible`) ne ferme rien : elle remonte (503) et la requête suivante réessaie.
 * Deux requêtes de la même session ne renouvellent pas le jeton ensemble : les routes à session sont bloquantes
 * (`->block()`, routes/web.php), la seconde attend et relit les jetons renouvelés par la première.
 */
final class GardeDeSession implements Guard
{
    /** @var WeakMap<Request, array{personne: ?PersonneConnectee}> */
    private WeakMap $resolues;

    /**
     * @param  Closure(): Request  $requete  la requête en cours, relue à chaque appel
     * @param  int  $marge  secondes avant l'expiration du jeton d'accès où il est renouvelé
     */
    public function __construct(
        private readonly Authentification $auth,
        private readonly Closure $requete,
        private readonly int $marge = 60,
    ) {
        $this->resolues = new WeakMap;
    }

    public function user(): ?PersonneConnectee
    {
        $requete = ($this->requete)();
        if (! isset($this->resolues[$requete])) {
            $this->resolues[$requete] = ['personne' => $this->resoudre($requete)];
        }

        return $this->resolues[$requete]['personne'];
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function guest(): bool
    {
        return ! $this->check();
    }

    public function id(): ?string
    {
        return $this->user()?->getAuthIdentifier();
    }

    /**
     * Les identifiants se vérifient chez le service d'identité (ConnexionController), jamais par ce garde.
     *
     * @param  array<string, mixed>  $credentials
     */
    public function validate(array $credentials = []): bool
    {
        return false;
    }

    public function hasUser(): bool
    {
        $requete = ($this->requete)();

        return isset($this->resolues[$requete]) && $this->resolues[$requete]['personne'] !== null;
    }

    public function setUser(Authenticatable $user): static
    {
        if (! $user instanceof PersonneConnectee) {
            throw new InvalidArgumentException('Le garde web ne connaît que PersonneConnectee.');
        }
        $this->resolues[($this->requete)()] = ['personne' => $user];

        return $this;
    }

    /** Oublie la personne de la requête en cours : le prochain appel redemande au service d'identité. */
    public function forgetUser(): static
    {
        unset($this->resolues[($this->requete)()]);

        return $this;
    }

    private function resoudre(Request $requete): ?PersonneConnectee
    {
        // Les pages publiques n'ont pas de session : visiteur, sans aucun appel.
        if (! $requete->hasSession()) {
            return null;
        }
        $session = new SessionDeLaPersonne($requete->session());
        $ouverte = $session->courante();
        if ($ouverte === null) {
            return null;
        }

        try {
            if ($ouverte->expireDansMoinsDe($this->marge, now()->getTimestamp())) {
                $ouverte = $this->auth->renouveler($ouverte->renouvellement);
                $session->garder($ouverte);
            }

            return new PersonneConnectee($this->auth->identifier($ouverte->acces));
        } catch (SessionFermee|ProfilAbsent $e) {
            $session->fermer();
            $requete->session()->flash('statut', $e->getMessage());

            return null;
        }
    }
}
