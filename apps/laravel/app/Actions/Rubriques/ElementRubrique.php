<?php

namespace App\Actions\Rubriques;

use App\Actions\Pages\ConflitElement;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Support\Enseignement;
use App\Support\TelephoneCongo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** L'élément de la page qu'une proposition de rubrique remplacerait, et rien d'autre. */
final class ElementRubrique
{
    /** Clé de la proposition où dort la valeur en ligne au moment de l'envoi. */
    public const AVANT = 'element_avant';

    private const LIBELLES = [
        'label' => 'Libellé du site', 'name' => 'Nom', 'acronym' => 'Sigle', 'kind' => 'Type', 'founded_year' => 'Année de fondation',
        'website_url' => 'Site web', 'facebook_url' => 'Facebook', 'facebook_public' => 'Facebook affiché',
        'city' => 'Ville', 'district' => 'Arrondissement', 'neighbourhood' => 'Quartier', 'landmark' => 'Repère',
        'latitude' => 'Latitude', 'longitude' => 'Longitude',
        'cycles' => 'Cycles', 'teaching_languages' => 'Langues', 'shifts' => 'Horaires', 'curriculum_note' => 'Précision',
        'show_openings_public' => 'Places affichées', 'show_class_sizes_public' => 'Effectifs affichés',
        'openings' => 'Places', 'class_sizes' => 'Effectifs', 'statement_stated_on' => 'Déclaré le',
    ];

    /**
     * La valeur en ligne de l'élément visé.
     *
     * @param  array<string,mixed>  $contenu
     * @return array<string,mixed>
     */
    public function valeur(Campus $site, string $rubrique, string $operation, ?string $cible, array $contenu): array
    {
        $apres = $contenu['apres'] ?? [];

        return match ($rubrique) {
            'identite' => ['label' => $site->label] + (($contenu['touche_commun'] ?? false)
                ? $site->institution->only(['name', 'acronym', 'kind', 'founded_year', 'website_url', 'facebook_url', 'facebook_public'])
                : []),
            'localisation' => $site->only(['city', 'district', 'neighbourhood', 'landmark', 'latitude', 'longitude']),
            'enseignement' => [
                'cycles' => $site->cycles()->actifs()->orderBy('cycle')->pluck('cycle')->all(),
                'teaching_languages' => collect($site->teaching_languages ?? [])->sort()->values()->all(),
                'shifts' => collect($site->shifts)->sort()->values()->all(),
                'curriculum_note' => $site->curriculum_note,
            ],
            'equipements' => ['lignes' => array_values(array_filter($site->facts ?? [], fn (array $fait): bool => ($fait['source'] ?? '') === 'ecole'
                || in_array($fait['key'] ?? '', array_column($apres['facts'] ?? [], 'key'), true)))],
            'places_effectifs' => [
                'show_openings_public' => (bool) $site->show_openings_public, 'show_class_sizes_public' => (bool) $site->show_class_sizes_public,
                'openings' => $site->openings ?? [], 'class_sizes' => $site->class_sizes ?? [],
            ],
            'mot_direction' => $site->only(['statement_body', 'statement_stated_on']),
            'admissions' => ['lignes' => $this->lignes($site->admissions, fn (array $a): bool => ($a['school_year'] ?? null) === $cible)],
            'agrements' => ['lignes' => $this->lignes($site->accreditations, fn (array $a): bool => in_array(ContenuRubrique::cleAgrement($a),
                [$cible, $apres === [] ? null : ContenuRubrique::cleAgrement($apres)], true))],
            'actualites' => ['lignes' => $this->lignes($site->posts, fn (array $p): bool => in_array(ContenuRubrique::cleActualite($p),
                [$cible, $apres === [] ? null : ContenuRubrique::cleActualite($apres)], true))],
            'photos' => ['lignes' => $this->photos($site, $operation, $cible, $apres['kind'] ?? null)],
            'telephone' => ['lignes' => array_values(array_intersect(ContenuRubrique::numerosAffiches($site), [TelephoneCongo::normaliser($cible)]))],
            default => [],
        };
    }

    public function conflit(CampusSectionProposal $item, Campus $site): ?ConflitElement
    {
        $contenu = $item->payload;
        $actuel = $this->valeur($site, $item->section, $item->operation, $item->target_key, $contenu);
        $texte = fn (array $champs): string => $this->texte($item->section, $actuel, $champs);

        if ($item->operation === 'retirer' && ! array_filter($actuel)) {
            return new ConflitElement($this->nom($item), 'il n’y figure plus');
        }
        if (isset($contenu[self::AVANT])) {
            return ConflitElement::entre($this->nom($item), $contenu[self::AVANT], $actuel, $texte);
        }

        // Demande envoyée avant que la valeur en ligne soit gardée : une publication du même élément suffit à l'opposer.
        return $this->publieDepuis($item) ? new ConflitElement($this->nom($item), $texte(array_keys($actuel))) : null;
    }

    /**
     * L'établissement est commun à plusieurs sites : son verrou range les publications venues de deux d'entre eux.
     */
    public function verrouillerCommun(CampusSectionProposal $item, Campus $site): void
    {
        if ($this->estCommun($item)) {
            $site->setRelation('institution', $site->institution()->lockForUpdate()->firstOrFail());
        }
    }

    private function estCommun(CampusSectionProposal $item): bool
    {
        return $item->section === 'mot_direction' || $this->genre($item) === 'logo'
            || ($item->section === 'identite' && ($item->payload['touche_commun'] ?? false));
    }

    private function publieDepuis(CampusSectionProposal $item): bool
    {
        if ($item->section === 'telephone' || ($this->genre($item) === 'gallery' && $item->operation === 'enregistrer')) {
            return false;
        }
        if ($item->section === 'enseignement' && PageProposal::query()->where('campus_id', $item->campus_id)
            ->whereIn('status', ['diffusee', 'echec', 'constatee'])->where('base_version', '>=', $item->base_version)->exists()) {
            return true;
        }

        return CampusSectionProposal::query()->where('institution_id', $item->institution_id)->where('section', $item->section)
            ->whereKeyNot($item->id)->whereNotNull('published_at')
            ->where(fn (Builder $q) => $q->where('published_at', '>=', $item->created_at)
                ->orWhere(fn (Builder $q) => $q->where('campus_id', $item->campus_id)->where('base_version', '>=', $item->base_version)))
            ->get()
            ->contains(fn (CampusSectionProposal $autre): bool => ($autre->campus_id === $item->campus_id || ($this->estCommun($item) && $this->estCommun($autre)))
                && match ($item->section) {
                    'photos' => $this->genre($autre) === $this->genre($item),
                    'admissions', 'agrements', 'actualites' => $autre->target_key === $item->target_key,
                    default => true,
                });
    }

    private function genre(CampusSectionProposal $item): ?string
    {
        return $item->section === 'photos' ? ($item->payload['apres']['kind'] ?? $item->payload['kind'] ?? null) : null;
    }

    /** Une photo de galerie s'ajoute sans rien remplacer. Un logo ou une couverture remplace la précédente.
     * @return list<string>
     */
    private function photos(Campus $site, string $operation, ?string $cible, ?string $genre): array
    {
        $actives = CampusMedia::query()->actifs()
            ->where(fn (Builder $q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id));
        if ($operation === 'retirer') {
            return $actives->whereKey($cible)->pluck('id')->all();
        }

        return $genre === 'gallery' ? [] : $actives->where('kind', $genre)->orderBy('id')->pluck('id')->all();
    }

    /** @param list<array<string,mixed>>|null $lignes
     * @param  callable(array<string,mixed>):bool  $choix
     * @return list<array<string,mixed>>
     */
    private function lignes(?array $lignes, callable $choix): array
    {
        return array_values(array_filter($lignes ?? [], $choix));
    }

    private function nom(CampusSectionProposal $item): string
    {
        $contenu = $item->payload['apres'] ?? $item->payload['avant'] ?? [];

        return match ($item->section) {
            'admissions' => 'Admissions '.$item->target_key,
            'agrements' => 'Référence administrative '.($contenu['reference'] ?? ''),
            'actualites' => 'Actualité '.($contenu['title'] ?? ''),
            'photos' => ContenuRubrique::GENRES_MEDIA[$this->genre($item)] ?? 'Photo',
            default => CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section,
        };
    }

    /** @param array<string,mixed> $actuel
     * @param  array<int,string>  $champs
     */
    private function texte(string $rubrique, array $actuel, array $champs): string
    {
        $morceaux = [];
        foreach ($champs as $champ) {
            $valeur = $actuel[$champ];
            $morceaux[] = match (true) {
                $champ === 'statement_body' => filled($valeur) ? '« '.$valeur.' »' : 'aucun mot affiché',
                $champ === 'statement_stated_on' && blank($valeur) => null,
                $champ === 'lignes' => $this->texteLignes($rubrique, $valeur),
                default => self::LIBELLES[$champ].' : '.$this->texteChamp($champ, $valeur),
            };
        }

        return implode(' · ', array_filter($morceaux));
    }

    private function texteChamp(string $champ, mixed $valeur): string
    {
        $listes = ['cycles' => Enseignement::CYCLES, 'teaching_languages' => ContenuRubrique::LANGUES, 'shifts' => PageProposal::HORAIRES];
        $ligne = fn (string $cle, array $etats): string => implode(', ', array_map(
            fn (array $l): string => (Enseignement::CYCLES[$l['cycle'] ?? ''] ?? '').' '.Str::lcfirst($etats[$l[$cle] ?? ''] ?? ''), $valeur,
        ));

        return match (true) {
            is_bool($valeur) => $valeur ? 'oui' : 'non',
            blank($valeur) => 'non renseigné',
            isset($listes[$champ]) => implode(', ', array_map(fn (string $v): string => $listes[$champ][$v] ?? $v, $valeur)),
            $champ === 'openings' => $ligne('state', ContenuRubrique::ETATS_PLACES),
            $champ === 'class_sizes' => $ligne('band', ContenuRubrique::TRANCHES_EFFECTIFS),
            $champ === 'kind' => Enseignement::TYPES[$valeur] ?? $valeur,
            $champ === 'statement_stated_on' => Enseignement::date($valeur),
            default => (string) $valeur,
        };
    }

    /** @param list<mixed> $lignes */
    private function texteLignes(string $rubrique, array $lignes): string
    {
        if ($lignes === []) {
            return 'rien n’est affiché';
        }

        return match ($rubrique) {
            'equipements' => implode(', ', array_map(fn (array $f): string => ($f['label'] ?? $f['key'] ?? '').' : '
                .Str::lcfirst(ContenuRubrique::ETATS_EQUIPEMENT[$f['value'] ?? ''] ?? '').(filled($f['note'] ?? null) ? ' ('.$f['note'].')' : ''), $lignes)),
            'admissions' => implode(' · ', array_filter([$lignes[0]['where_to_apply'] ?? null,
                ...array_map(fn (array $e): string => (($e['label'] ?? null) ?: (ContenuRubrique::ETAPES_ADMISSION[$e['step'] ?? ''] ?? '')).' le '.Enseignement::date($e['starts_on']), $lignes[0]['steps'] ?? []),
            ])) ?: 'calendrier sans précision',
            'agrements' => implode(', ', array_column($lignes, 'reference')),
            'actualites' => implode(', ', array_column($lignes, 'title')),
            'photos' => 'une autre image a été mise en ligne',
            default => implode(', ', $lignes),
        };
    }
}
