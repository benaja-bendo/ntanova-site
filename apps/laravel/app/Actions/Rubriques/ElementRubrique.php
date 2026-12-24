<?php

namespace App\Actions\Rubriques;

use App\Actions\Pages\ConflitElement;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Support\Enseignement;
use App\Support\TelephoneCongo;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** L'élément de la page qu'une proposition de rubrique remplacerait, et rien d'autre. */
final class ElementRubrique
{
    /** Clé de la proposition où dort la valeur en ligne au moment de l'envoi. */
    public const AVANT = 'element_avant';

    /** La valeur que la publication a mise en ligne : elle dit plus tard si la demande a été remplacée. */
    public const APRES = 'element_apres';

    /** Listes dont chaque entrée se publie pour elle-même. */
    private const LISTES = ['cycles', 'teaching_languages', 'openings', 'class_sizes'];

    public const SOURCES = ['ecole' => 'd’après l’établissement', 'administration' => 'd’après NTanova', 'terrain' => 'vu sur place'];

    /** Les rubriques que fiche() écrit en entier. */
    public const DANS_LA_FICHE = ['identite', 'localisation', 'enseignement', 'equipements'];

    /** Ce qui accompagne la valeur pour la montrer, sans jamais opposer deux demandes. */
    private const HORS_CONFLIT = ['position_source', 'dates'];

    public const LIBELLES = [
        'label' => 'Libellé du site', 'name' => 'Nom', 'acronym' => 'Sigle', 'kind' => 'Type', 'founded_year' => 'Année de fondation',
        'website_url' => 'Site web', 'facebook_url' => 'Facebook', 'facebook_public' => 'Facebook affiché',
        'city' => 'Ville', 'district' => 'Arrondissement', 'neighbourhood' => 'Quartier', 'landmark' => 'Repère',
        'latitude' => 'Latitude', 'longitude' => 'Longitude', 'position_source' => 'Origine de la position', 'surveyed_at' => 'Visite sur place',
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
            'localisation' => $site->only(['city', 'district', 'neighbourhood', 'landmark', 'latitude', 'longitude', 'position_source'])
                + (isset($apres['surveyed_at']) ? ['surveyed_at' => $site->surveyed_at?->toIso8601String()] : []),
            'enseignement' => ['cycles' => $site->cycles()->actifs()->orderBy('cycle')->pluck('cycle')->all()] + (ContenuRubrique::cyclesSeuls($contenu) ? [] : [
                'teaching_languages' => collect($site->teaching_languages ?? [])->sort()->values()->all(),
                'curriculum_note' => $site->curriculum_note,
                'dates' => array_values(array_filter([
                    ['source' => $site->languages_source, 'date' => $site->languages_declared_on],
                    ...(ContenuRubrique::porteHoraires($contenu) ? [['source' => $site->shifts_source, 'date' => $site->shifts_declared_on]] : []),
                ], fn (array $d): bool => filled($d['date']))),
            ]) + (ContenuRubrique::porteHoraires($contenu) ? ['shifts' => collect($site->shifts)->sort()->values()->all()] : []),
            'equipements' => ['lignes' => $this->lignes($site->facts, fn (array $fait): bool => in_array(ContenuRubrique::cleEquipement($fait),
                ContenuRubrique::equipementsVises($contenu), true))],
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

    /**
     * Tout ce que dit la fiche, champ par champ, une fois ces demandes publiées : à lire en entier avant une première publication.
     *
     * @param  iterable<CampusSectionProposal>  $retenues
     * @return array<string,?string>
     */
    public function fiche(Campus $site, iterable $retenues = []): array
    {
        $ecole = $site->institution;
        $dit = $ecole->only(['name', 'kind', 'acronym']) + $site->only(['label', 'city', 'district', 'neighbourhood', 'landmark'])
            + ['cycles' => $site->cycles()->actifs()->pluck('cycle')->all()] + $site->only(['teaching_languages', 'shifts', 'surveyed_at', 'curriculum_note'])
            + $ecole->only(['founded_year', 'website_url', 'facebook_url', 'facebook_public'])
            + $site->only(['latitude', 'longitude', 'position_source']) + ['facts' => $site->facts ?? []];
        $photos = [];
        foreach ($retenues as $item) {
            $contenu = $item->payload;
            $apres = $contenu['apres'] ?? [];
            $dit = array_replace($dit, array_intersect_key(match ($item->section) {
                'identite' => ($contenu['touche_commun'] ?? false) ? $apres : Arr::only($apres, 'label'),
                // Sans origine nouvelle, celle de la position en place reste.
                'localisation' => Arr::whereNotNull(Arr::only($apres, 'position_source')) + Arr::except($apres, 'position_source'),
                'equipements' => ['facts' => ContenuRubrique::equipementsApres($dit['facts'], $item)],
                'photos' => [],
                default => $apres,
            }, $dit));
            if ($item->section === 'photos') {
                $photos[] = $this->cible($item);
            }
        }
        $dit['kind'] = $dit['kind'] === 'non_indique' ? null : $dit['kind'];
        $dit['facebook_url'] = $dit['facebook_public'] ? $dit['facebook_url'] : null;
        $textes = [];
        foreach (Arr::except($dit, ['facebook_public', 'latitude', 'longitude', 'position_source', 'facts']) as $champ => $valeur) {
            // Rares sur un brouillon : montrés seulement s'ils existent, pour que rien ne paraisse sans avoir été lu.
            if (filled($valeur) || ! in_array($champ, ['curriculum_note', 'founded_year', 'website_url', 'facebook_url'], true)) {
                $textes[self::LIBELLES[$champ]] = blank($valeur) ? null : self::texteChamp($champ, $valeur);
            }
        }

        return $textes + [
            'Position GPS' => $dit['latitude'] === null ? null
                : $dit['latitude'].', '.$dit['longitude'].' · '.(ContenuRubrique::SOURCES_POSITION[$dit['position_source'] ?? ''] ?? 'Origine non précisée'),
            'Équipements' => $dit['facts'] === [] ? null : $this->texteLignes('equipements', $dit['facts']),
        ] + ($photos === [] ? [] : ['Photos' => implode(', ', $photos)]);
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

    /** À appeler une fois la page écrite : garde ce que la demande vient de mettre en ligne et passe ce qu'elle remplace. */
    public function noterPublication(CampusSectionProposal $item, Campus $site): void
    {
        $item->payload = [self::APRES => $this->valeur($site->fresh('institution') ?? $site, $item->section, $item->operation, $item->target_key, $item->payload)] + $item->payload;
        $item->save();
        $this->reviserEnLigne($site, $item->section, $item->id);
    }

    /** Les demandes publiées de cette rubrique dont le contenu n'est plus en ligne : elles ne seront plus jamais vérifiées. */
    public function reviserEnLigne(Campus $site, string $rubrique, ?string $sauf = null): void
    {
        $statuts = [...CampusSectionProposal::A_VERIFIER, 'constatee'];
        CampusSectionProposal::query()->with('campus.institution')->where('institution_id', $site->institution_id)->where('section', $rubrique)
            ->whereIn('status', $statuts)->when($sauf, fn (Builder $q) => $q->whereKeyNot($sauf))->orderBy('id')->get()
            ->reject(fn (CampusSectionProposal $item): bool => $item->campus !== null && $this->encoreEnLigne($item, $item->campus))
            ->each(fn (CampusSectionProposal $item): int => CampusSectionProposal::query()->whereKey($item->id)->whereIn('status', $statuts)
                ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]));
    }

    /** Ce que cette demande a changé, et cela seul, est-il toujours en ligne ? Un champ voisin modifié depuis ne compte pas. */
    public function encoreEnLigne(CampusSectionProposal $item, Campus $site): bool
    {
        $contenu = $item->payload;
        if ($item->section === 'photos' && isset($contenu['media_id'])) {
            // Une photo publiée y est encore ; une photo retirée n'y est pas revenue.
            return CampusMedia::query()->actifs()->whereKey($contenu['media_id'])->exists() === ($item->operation !== 'retirer');
        }
        if (! isset($contenu[self::APRES])) {
            // Demande publiée avant que cette valeur soit gardée : une publication plus récente du même élément la remplace.
            return ! $this->publieApres($item, $item->published_at?->addSecond());
        }
        $apres = Arr::except($contenu[self::APRES], self::HORS_CONFLIT);
        $avant = $contenu[self::AVANT] ?? [];
        $actuel = $this->valeur($site, $item->section, $item->operation, $item->target_key, $contenu);
        if ($item->section === 'equipements') {
            [$apres, $avant] = [$this->equipements($apres['lignes']), $this->equipements($avant['lignes'] ?? [])];
            $actuel = $this->equipements($site->facts ?? []);
            // Un équipement retiré de la liste fait aussi partie du changement.
            $apres += array_fill_keys(array_keys($avant), null);
        }
        $changes = array_filter($apres, fn (mixed $valeur, string $champ): bool => ! array_key_exists($champ, $avant) || ! ConflitElement::memes($avant[$champ], $valeur), ARRAY_FILTER_USE_BOTH);
        foreach ($changes ?: $apres as $champ => $valeur) {
            $enLigne = $actuel[$champ] ?? null;
            if (in_array($champ, self::LISTES, true) && isset($avant[$champ])) {
                // Entrée par entrée : ce qui a été ajouté y est encore, ce qui a été retiré n'est pas revenu.
                $retirees = $this->absentes($avant[$champ], $valeur);
                $intact = $this->absentes($this->absentes($valeur, $avant[$champ]), $enLigne) === [] && $this->absentes($retirees, $enLigne) === $retirees;
            } else {
                $intact = ConflitElement::memes($valeur, $enLigne);
            }
            if (! $intact) {
                return false;
            }
        }

        return true;
    }

    /** L'état montré aux familles, équipement par équipement ; redire le même état un autre jour ne change rien.
     * @param  list<array<string,mixed>>  $lignes
     * @return array<string,array<string,mixed>>
     */
    private function equipements(array $lignes): array
    {
        return collect($lignes)->mapWithKeys(fn (array $fait): array => [ContenuRubrique::cleEquipement($fait) => Arr::only($fait, ['label', 'value', 'note'])])->all();
    }

    /** Les entrées d'une liste qui manquent dans une autre.
     * @param  list<mixed>  $liste
     * @param  list<mixed>  $autre
     * @return list<mixed>
     */
    private function absentes(array $liste, array $autre): array
    {
        return array_values(array_filter($liste, fn (mixed $entree): bool => ! array_any($autre, fn (mixed $e): bool => ConflitElement::memes($e, $entree))));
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

    /** Un relais est repassé : la date de visite change, le lieu reste celui que la page montre déjà. */
    public function visiteSeule(CampusSectionProposal $item, Campus $site): bool
    {
        $apres = $item->payload['apres'] ?? [];
        if ($item->section !== 'localisation' || ! isset($apres['surveyed_at'])) {
            return false;
        }
        foreach (['latitude', 'longitude'] as $champ) {
            if (($apres[$champ] === null) !== ($site->$champ === null) || (float) $apres[$champ] !== (float) $site->$champ) {
                return false;
            }
        }

        return array_all(['city', 'district', 'neighbourhood', 'landmark', 'position_source'], fn (string $champ): bool => $apres[$champ] === $site->$champ);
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

        return $this->publieApres($item, $item->created_at, fn (Builder $q) => $q->where('campus_id', $item->campus_id)->where('base_version', '>=', $item->base_version));
    }

    /**
     * Une autre demande publiée a-t-elle touché le même élément depuis cette date ?
     *
     * @param  (callable(Builder<CampusSectionProposal>): mixed)|null  $ou
     */
    private function publieApres(CampusSectionProposal $item, ?CarbonInterface $depuis, ?callable $ou = null): bool
    {
        return CampusSectionProposal::query()->where('institution_id', $item->institution_id)->where('section', $item->section)
            ->whereKeyNot($item->id)->whereNotNull('published_at')
            ->where(fn (Builder $q) => $q->where('published_at', '>=', $depuis)->when($ou, fn (Builder $q) => $q->orWhere($ou)))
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
            in_array($champ, ['statement_stated_on', 'surveyed_at'], true) => (string) Enseignement::date($valeur),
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
            filled($l['said_on'] ?? null) ? 'annoncé le '.Enseignement::date($l['said_on']).', '.self::SOURCES[$l['source'] ?? 'ecole'] : null,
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

    /** @param array<string,mixed> $fait */
    public static function etatEquipement(array $fait): string
    {
        return ContenuRubrique::ETATS_EQUIPEMENT[ContenuRubrique::etatConnu($fait)] ?? 'Non précisé';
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
