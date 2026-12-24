<?php

namespace App\Support\Demandes;

use App\Actions\Pilotage\DemandesATraiter;
use Illuminate\Http\Request;

/**
 * L'endroit de la liste « À traiter » d'où vient la personne : le filtre, la page, la demande ouverte et la suivante.
 * Tout vient de l'adresse et tout est contrôlé ici : jamais une adresse de retour, seulement de quoi la reconstruire.
 */
final readonly class Place
{
    /** Rangée à part dans l'adresse : l'écran ouvert a parfois sa propre « page » ou son propre filtre. */
    public const CHAMP = 'place';

    public function __construct(
        public ?string $filtre = null,
        public ?int $page = null,
        public ?string $demande = null,
        public ?string $suite = null,
    ) {}

    /** @param array<mixed> $valeurs */
    public static function lire(array $valeurs): self
    {
        $cle = fn (string $nom): ?string => is_string($valeur = $valeurs[$nom] ?? null) && preg_match(DemandesATraiter::CLE, $valeur) ? $valeur : null;
        $filtre = $valeurs['filtre'] ?? null;

        return new self(
            is_string($filtre) && isset(DemandesATraiter::FILTRES[$filtre]) ? $filtre : null,
            max(0, (int) filter_var($valeurs['page'] ?? null, FILTER_VALIDATE_INT)) ?: null,
            $cle('demande'),
            $cle('suite'),
        );
    }

    /** L'écran a été ouvert depuis la liste ; rien s'il vient du menu. */
    public static function portee(Request $request): ?self
    {
        $valeurs = $request->query(self::CHAMP);
        $place = is_array($valeurs) ? self::lire($valeurs) : null;

        return $place?->demande === null ? null : $place;
    }

    /** Pour les liens et les formulaires d'un écran : la place continue avec eux, s'il y en a une. */
    public static function garder(string $adresse): string
    {
        return self::portee(request())?->sur($adresse) ?? $adresse;
    }

    /** L'identifiant de la demande à montrer en premier, quand elle vient de cette source. */
    public static function visee(Request $request, string $source): ?string
    {
        [$venue, $id] = explode('.', (string) self::portee($request)?->demande, 2) + [null, null];

        return $venue === $source ? $id : null;
    }

    public function sur(string $adresse): string
    {
        [$debut, $ancre] = explode('#', $adresse, 2) + [1 => null];
        [$chemin, $requete] = explode('?', $debut, 2) + [1 => ''];
        parse_str($requete, $valeurs);

        return $chemin.'?'.http_build_query([self::CHAMP => $this->valeurs()] + $valeurs).($ancre === null ? '' : '#'.$ancre);
    }

    /** @return array<string, string|int> */
    public function valeurs(): array
    {
        return array_filter(['filtre' => $this->filtre, 'page' => $this->page, 'demande' => $this->demande, 'suite' => $this->suite]);
    }

    public function pour(string $demande): self
    {
        return new self($this->filtre, $this->page, $demande, $this->suite);
    }

    /** La liste, avec cette demande toujours ouverte. */
    public function ouverte(): string
    {
        return route('admin', $this->valeurs());
    }

    /** La liste, à la ligne de cette demande : le chemin du retour, sans rien décider. */
    public function ligne(): string
    {
        return $this->liste($this->demande);
    }

    /** La liste, là où elle reprend après une décision. */
    public function reprise(): string
    {
        return $this->liste($this->suite);
    }

    private function liste(?string $cle): string
    {
        return route('admin', array_filter(['filtre' => $this->filtre, 'page' => $this->page, 'suite' => $cle])).($cle === null ? '' : '#ligne-'.$cle);
    }
}
