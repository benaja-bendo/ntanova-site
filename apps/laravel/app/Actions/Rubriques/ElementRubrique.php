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
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** L'élément de la page qu'une proposition de rubrique remplacerait, et rien d'autre. */
final class ElementRubrique
{
    /** Clé de la proposition où dort la valeur en ligne au moment de l'envoi. */
    public const AVANT = 'element_avant';

    public const SOURCES = ['ecole' => 'd’après l’établissement', 'administration' => 'd’après NTanova', 'terrain' => 'vu sur place'];

    /** Ce qui accompagne la valeur pour la montrer, sans jamais opposer deux demandes. */
    private const HORS_CONFLIT = ['position_source', 'dates'];

    public const LIBELLES = [
        'label' => 'Libellé du site', 'name' => 'Nom', 'acronym' => 'Sigle', 'kind' => 'Type', 'founded_year' => 'Année de fondation',
        'website_url' => 'Site web', 'facebook_url' => 'Facebook', 'facebook_public' => 'Facebook affiché',
        'city' => 'Ville', 'district' => 'Arrondissement', 'neighbourhood' => 'Quartier', 'landmark' => 'Repère',
        'latitude' => 'Latitude', 'longitude' => 'Longitude', 'position_source' => 'Origine de la position',
        'cycles' => 'Cycles', 'teaching_languages' => 'Langues', 'shifts' => 'Horaires', 'curriculum_note' => 'Précision',
        'show_openings_public' => 'Places affichées', 'show_class_sizes_public' => 'Effectifs affichés',
        'openings' => 'Places', 'class_sizes' => 'Effectifs', 'statement_body' => 'Mot de la direction', 'statement_stated_on' => 'Déclaré le',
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
            'localisation' => $site->only(['city', 'district', 'neighbourhood', 'landmark', 'latitude', 'longitude', 'position_source']),
            'enseignement' => [
                'cycles' => $site->cycles()->actifs()->orderBy('cycle')->pluck('cycle')->all(),
                'teaching_languages' => collect($site->teaching_languages ?? [])->sort()->values()->all(),
                'curriculum_note' => $site->curriculum_note,
                'dates' => array_values(array_filter([
                    ['source' => $site->languages_source, 'date' => $site->languages_declared_on],
                    ...(ContenuRubrique::porteHoraires($contenu) ? [['source' => $site->shifts_source, 'date' => $site->shifts_declared_on]] : []),
                ], fn (array $d): bool => filled($d['date']))),
            ] + (ContenuRubrique::porteHoraires($contenu) ? ['shifts' => collect($site->shifts)->sort()->values()->all()] : []),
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
        $actuel = Arr::except($this->valeur($site, $item->section, $item->operation, $item->target_key, $contenu), self::HORS_CONFLIT);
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

    public function estCommun(CampusSectionProposal $item): bool
    {
        return $item->section === 'mot_direction' || $this->genre($item) === 'logo'
            || ($item->section === 'identite' && ($item->payload['touche_commun'] ?? false));
    }

    private function publieDepuis(CampusSectionProposal $item): bool
    {
        if ($item->section === 'telephone' || ($this->genre($item) === 'gallery' && $item->operation === 'enregistrer')) {
            return false;
        }
        if ($item->section === 'enseignement' && ContenuRubrique::porteHoraires($item->payload) && PageProposal::query()->where('campus_id', $item->campus_id)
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

    /** La photo encore en ligne que la demande remplace ou retire. */
    public function photoEnLigne(CampusSectionProposal $item, Campus $site): ?CampusMedia
    {
        $valeur = in_array($item->status, CampusSectionProposal::EN_COURS, true)
            ? $this->valeur($site, $item->section, $item->operation, $item->target_key, $item->payload)
            : $item->payload[self::AVANT] ?? ['lignes' => [$item->operation === 'retirer' ? $item->target_key : null]];

        return CampusMedia::query()->actifs()->find($valeur['lignes'][0] ?? null);
    }

    /** Ce que la demande vise dans sa rubrique : l'année, la référence, le titre ou l'emplacement de la photo. */
    public function cible(CampusSectionProposal $item): ?string
    {
        $contenu = $item->payload['apres'] ?? $item->payload['avant'] ?? [];

        return match ($item->section) {
            'admissions' => $item->target_key,
            'agrements' => $contenu['reference'] ?? null,
            'actualites' => $contenu['title'] ?? null,
            'photos' => ContenuRubrique::GENRES_MEDIA[$this->genre($item)] ?? ($this->genre($item) === 'signboard' ? 'Photo d’enseigne' : 'Photo'),
            default => null,
        };
    }

    private function nom(CampusSectionProposal $item): string
    {
        return match ($item->section) {
            'admissions' => 'Admissions '.$this->cible($item),
            'agrements' => 'Référence administrative '.$this->cible($item),
            'actualites' => 'Actualité '.$this->cible($item),
            'photos' => (string) $this->cible($item),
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
                default => self::LIBELLES[$champ].' : '.self::texteChamp($champ, $valeur),
            };
        }

        return implode(' · ', array_filter($morceaux));
    }

    public static function texteChamp(string $champ, mixed $valeur): string
    {
        $listes = ['cycles' => Enseignement::CYCLES, 'teaching_languages' => ContenuRubrique::LANGUES, 'shifts' => PageProposal::HORAIRES];

        return match (true) {
            is_bool($valeur) => $valeur ? 'oui' : 'non',
            blank($valeur) => 'non renseigné',
            // L'ordre de la liste fermée : deux saisies des mêmes cases se lisent pareil.
            isset($listes[$champ]) => implode(', ', array_intersect_key($listes[$champ], array_flip($valeur))),
            in_array($champ, ['openings', 'class_sizes'], true) => implode(' ; ', self::textesPlaces($champ, $valeur)),
            $champ === 'kind' => Enseignement::TYPES[$valeur] ?? 'Autre statut',
            $champ === 'position_source' => ContenuRubrique::SOURCES_POSITION[$valeur] ?? 'Origine non précisée',
            $champ === 'statement_stated_on' => (string) Enseignement::date($valeur),
            default => (string) $valeur,
        };
    }

    /** @param list<array<string,mixed>> $lignes
     * @return list<string>
     */
    public static function textesPlaces(string $champ, array $lignes): array
    {
        return array_map(fn (array $l): string => implode(' · ', array_filter([
            Enseignement::CYCLES[$l['cycle'] ?? ''] ?? null, $l['level_label'] ?? null,
            $champ === 'openings' ? ContenuRubrique::ETATS_PLACES[$l['state'] ?? ''] ?? null : ContenuRubrique::TRANCHES_EFFECTIFS[$l['band'] ?? ''] ?? null,
            $l['detail'] ?? null,
            filled($l['said_on'] ?? null) ? 'annoncé le '.Enseignement::date($l['said_on']) : null,
            filled($l['expires_on'] ?? null) ? 'valable jusqu’au '.Enseignement::date($l['expires_on']) : null,
        ])), $lignes);
    }

    /** @param list<array<string,mixed>> $etapes
     * @return list<string>
     */
    public static function textesEtapes(array $etapes): array
    {
        return array_map(fn (array $e): string => (($e['label'] ?? null) ?: (ContenuRubrique::ETAPES_ADMISSION[$e['step'] ?? ''] ?? 'Étape'))
            .(filled($e['ends_on'] ?? null)
                ? ' du '.Enseignement::date($e['starts_on'] ?? null).' au '.Enseignement::date($e['ends_on'])
                : ' le '.Enseignement::date($e['starts_on'] ?? null)), $etapes);
    }

    /** Les fiches reprises de l'ancien site disent « oui » et « non ».
     * @param  array<string,mixed>  $fait
     */
    public static function etatEquipement(array $fait): string
    {
        $etat = ['oui' => 'present', 'non' => 'absent'][$fait['value'] ?? ''] ?? $fait['value'] ?? '';

        return ContenuRubrique::ETATS_EQUIPEMENT[$etat] ?? 'Non précisé';
    }

    /** @param list<mixed> $lignes */
    private function texteLignes(string $rubrique, array $lignes): string
    {
        if ($lignes === []) {
            return 'rien n’est affiché';
        }

        return match ($rubrique) {
            'equipements' => implode(', ', array_map(fn (array $f): string => ($f['label'] ?? ContenuRubrique::EQUIPEMENTS[$f['key'] ?? ''] ?? 'Équipement').' : '
                .Str::lcfirst(self::etatEquipement($f)).(filled($f['note'] ?? null) ? ' ('.$f['note'].')' : ''), $lignes)),
            'admissions' => implode(' · ', array_filter([$lignes[0]['where_to_apply'] ?? null, ...self::textesEtapes($lignes[0]['steps'] ?? [])])) ?: 'calendrier sans précision',
            'agrements' => implode(', ', array_column($lignes, 'reference')),
            'actualites' => implode(', ', array_column($lignes, 'title')),
            'photos' => 'une autre image a été mise en ligne',
            default => implode(', ', $lignes),
        };
    }
}
