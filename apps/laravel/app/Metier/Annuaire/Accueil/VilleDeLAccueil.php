<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

/** Une ville qui a au moins une fiche publiée, ses arrondissements fournis et son dessin quand il existe. */
final readonly class VilleDeLAccueil
{
    /** Les villes dessinées pour l'accueil (DESSINS_DES_VILLES dans src/modele/accueil.ts). */
    private const array DESSINS = [
        'brazzaville' => 'ville-brazzaville',
        'pointe-noire' => 'ville-pointe-noire',
        'ouesso' => 'ville-ouesso',
    ];

    /** @param  list<LieuDeLAccueil>  $puces  Du plus fourni au moins fourni, puis par nom. */
    public function __construct(
        public string $nom,
        public string $slug,
        public int $total,
        public array $puces,
    ) {}

    /** Le nom du dessin de la ville, dans public/dessins du site Astro ; rien pour une ville nouvelle. */
    public function dessin(): ?string
    {
        return self::DESSINS[$this->slug] ?? null;
    }

    public function compte(): string
    {
        return Compte::ecoles($this->total);
    }

    /** « Bacongo, Makélékélé… » : les deux arrondissements les plus fournis, et des points de suite s'il y en a d'autres. */
    public function arrondissementsCites(int $nombre = 2): string
    {
        $noms = array_map(fn (LieuDeLAccueil $lieu) => $lieu->nom, array_slice($this->puces, 0, $nombre));

        return $noms === [] ? '' : implode(', ', $noms).(count($this->puces) > $nombre ? '…' : '');
    }
}
