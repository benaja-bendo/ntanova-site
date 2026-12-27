<?php

namespace App\Support\Demandes;

use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Pilotage\ListesDuCatalogue;
use App\Enums\Publication;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * L'endroit d'où vient la personne : la liste « À traiter », ou le dossier d'une école. Le filtre, la page, la demande ouverte et la suivante.
 * Tout vient de l'adresse et tout est contrôlé ici : jamais une adresse de retour, seulement de quoi la reconstruire.
 */
final readonly class Place
{
    /** Rangée à part dans l'adresse : l'écran ouvert a parfois sa propre « page » ou son propre filtre. */
    public const CHAMP = 'place';

    /** La recherche de la page « Écoles », quand le dossier a été ouvert depuis elle. */
    public const ECOLES = 'ecoles';

    public function __construct(
        public ?string $filtre = null,
        public ?int $page = null,
        public ?string $demande = null,
        public ?string $suite = null,
        /** Le site dont le dossier est ouvert : on y décide, et on y revient. */
        public ?string $dossier = null,
        /** D'où ce dossier a été ouvert, relu et réécrit par `venue()`. */
        public string $venue = '',
    ) {}

    /** @param array<mixed> $valeurs */
    public static function lire(array $valeurs): self
    {
        $cle = fn (string $nom): ?string => is_string($valeur = $valeurs[$nom] ?? null) && preg_match(DemandesATraiter::CLE, $valeur) ? $valeur : null;

        return new self(
            DemandesATraiter::filtre($valeurs['filtre'] ?? null),
            max(0, (int) filter_var($valeurs['page'] ?? null, FILTER_VALIDATE_INT)) ?: null,
            $cle('demande'),
            $cle('suite'),
            $dossier = Str::isUuid($valeurs['dossier'] ?? null) ? $valeurs['dossier'] : null,
            $dossier !== null && is_string($valeurs['venue'] ?? null) ? self::venue($valeurs['venue']) : '',
        );
    }

    /** L'origine d'un dossier, en clair dans son adresse : la place dans « À traiter », ou la recherche dans « Écoles ». */
    public static function venue(string $requete): string
    {
        parse_str($requete, $valeurs);
        $liste = is_array($valeurs[self::CHAMP] ?? null) ? self::lire(array_diff_key($valeurs[self::CHAMP], ['dossier' => 1]))->valeurs() : [];

        return http_build_query(array_filter([self::CHAMP => $liste, self::ECOLES => $liste === [] ? self::recherche($valeurs[self::ECOLES] ?? null) : []]));
    }

    /** @return array<string, string|int> */
    public static function recherche(mixed $valeurs): array
    {
        $texte = fn (string $nom): string => is_array($valeurs) && is_string($valeurs[$nom] ?? null) ? $valeurs[$nom] : '';

        return array_filter([
            'recherche' => mb_substr(trim($texte('recherche')), 0, 120),
            'statut' => Publication::tryFrom($texte('statut'))->value ?? '',
            'liste' => isset(ListesDuCatalogue::LISTES[$texte('liste')]) ? $texte('liste') : '',
            'page' => max(0, (int) filter_var($texte('page'), FILTER_VALIDATE_INT)),
        ], fn (string|int $valeur): bool => ! in_array($valeur, ['', 0], true));
    }

    /** L'écran a été ouvert depuis la liste, ou depuis un dossier ; rien s'il vient du menu. */
    public static function portee(Request $request): ?self
    {
        $valeurs = $request->query(self::CHAMP);
        $place = is_array($valeurs) ? self::lire($valeurs) : null;

        return $place?->demande === null && $place?->dossier === null ? null : $place;
    }

    /**
     * Le lien du haut d'un écran : d'où il s'ouvre d'habitude. Rien si la personne vient de la liste ou d'un dossier, dont le lien passe devant.
     *
     * @return array{adresse: string, libelle: string}|null
     */
    public static function retour(string $adresse, string $libelle): ?array
    {
        return self::portee(request()) === null ? ['adresse' => $adresse, 'libelle' => $libelle] : null;
    }

    /** Une liste ouverte par le menu : le chemin vers « À traiter ». @return array{adresse: string, libelle: string}|null */
    public static function versATraiter(): ?array
    {
        return self::retour(route('admin'), 'À traiter');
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
        return array_filter(['filtre' => $this->filtre, 'page' => $this->page, 'demande' => $this->demande, 'suite' => $this->suite,
            'dossier' => $this->dossier, 'venue' => $this->venue]);
    }

    public function pour(string $demande, ?string $suite = null): self
    {
        return new self($this->filtre, $this->page, $demande, $suite ?? $this->suite, $this->dossier, $this->venue);
    }

    /** La liste, ou le dossier, avec cette demande toujours ouverte. */
    public function ouverte(): string
    {
        return $this->dossier === null ? route('admin', $this->valeurs()) : $this->liste($this->demande, 'demande');
    }

    /** Ce que dit le lien du haut. */
    public function libelle(): string
    {
        return $this->dossier === null ? 'À traiter' : 'Dossier de l’école';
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

    private function liste(?string $cle, string $nom = 'suite'): string
    {
        if ($this->dossier !== null) {
            parse_str($this->venue, $venue);

            return route('admin.catalogue.site', array_filter(['site' => $this->dossier, 'page' => $this->page, $nom => $cle]) + $venue);
        }

        return route('admin', array_filter(['filtre' => $this->filtre, 'page' => $this->page, 'suite' => $cle])).($cle === null ? '' : '#ligne-'.$cle);
    }
}
