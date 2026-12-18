<?php

declare(strict_types=1);

namespace App\Infrastructure\Supabase;

use App\Metier\Acces\JetonDAcces;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Les fonctions `public` de la base, appelées par la Data API de Supabase au nom de la personne connectée.
 *
 * Une session PHP ne renseigne pas `auth.uid()` : c'est le jeton d'accès de la personne, transmis tel quel, qui dit à
 * la base qui agit. La base contrôle alors les droits (mandats, administration, second facteur), écrit et journalise
 * dans la même transaction. Laravel ne possède aucun rôle SQL d'écriture et ne fabrique jamais d'identité : sans jeton,
 * l'appel part avec la seule clé publique, comme un visiteur. Seul le schéma `public` est demandé ; `prive` n'est
 * pas exposé par la Data API (`supabase/config.toml`).
 */
final readonly class DataApi
{
    public function __construct(
        private string $url,
        #[\SensitiveParameter] private string $clePublique,
        private int $delai = 5,
    ) {
        if ($clePublique === '') {
            throw new InvalidArgumentException('La clé publique de la Data API manque (NTANOVA_DONNEES_CLE_PUBLIQUE).');
        }
    }

    /**
     * Les lignes qu'une table ou une vue `public` laisse lire à la personne (règles de ligne de la base), filtrées par
     * égalité. Pour une lecture simple que la base protège déjà, comme son propre profil.
     *
     * @param  list<string>  $colonnes
     * @param  array<string, string>  $egalites
     * @return list<array<string, mixed>>
     *
     * @throws ErreurDeLaBase
     */
    public function lire(string $relation, array $colonnes, array $egalites, ?JetonDAcces $jeton = null): array
    {
        foreach ([$relation, ...$colonnes, ...array_keys($egalites)] as $nom) {
            self::exigerUnNomSimple($nom);
        }
        $filtres = array_map(fn (string $valeur) => 'eq.'.$valeur, $egalites);

        try {
            $reponse = $this->requete($jeton)->get("/rest/v1/{$relation}", ['select' => implode(',', $colonnes), ...$filtres]);
        } catch (ConnectionException) {
            throw ErreurDeLaBase::indisponible($relation);
        }
        if ($reponse->failed()) {
            throw ErreurDeLaBase::depuis($relation, $reponse);
        }
        $lignes = $reponse->json();

        /** @var list<array<string, mixed>> */
        return is_array($lignes) ? array_values(array_filter($lignes, is_array(...))) : [];
    }

    /**
     * Une fonction, un appel, une transaction dans la base.
     *
     * @param  array<string, mixed>  $parametres  les paramètres nommés de la fonction (`p_campus`…)
     *
     * @throws ErreurDeLaBase
     */
    public function appeler(string $fonction, array $parametres = [], ?JetonDAcces $jeton = null): mixed
    {
        self::exigerUnNomSimple($fonction);

        try {
            $reponse = $this->requete($jeton)
                ->withBody(json_encode((object) $parametres, JSON_THROW_ON_ERROR))
                ->post("/rest/v1/rpc/{$fonction}");
        } catch (ConnectionException) {
            throw ErreurDeLaBase::indisponible($fonction);
        }

        if ($reponse->failed()) {
            throw ErreurDeLaBase::depuis($fonction, $reponse);
        }

        return $reponse->json();
    }

    private function requete(?JetonDAcces $jeton): PendingRequest
    {
        return Http::baseUrl($this->url)
            ->timeout($this->delai)
            ->acceptJson()
            ->withHeaders([
                'apikey' => $this->clePublique,
                'Accept-Profile' => 'public',
                'Content-Profile' => 'public',
            ])
            ->withToken($jeton?->valeur() ?? $this->clePublique);
    }

    private static function exigerUnNomSimple(string $nom): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,62}$/', $nom) !== 1) {
            throw new InvalidArgumentException("Nom refusé : {$nom}.");
        }
    }
}
