<?php

namespace App\Actions\Ecoles;

use App\Actions\Recherche\TexteRecherche;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\DemandeEnAttente;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Enseignement;
use Illuminate\Validation\ValidationException;

/**
 * La fiche d'une école à côté d'un relevé, ligne par ligne. Rien n'est remplacé sans choix,
 * et chaque remplacement devient une demande à relire : la page publique ne change pas ici.
 *
 * @phpstan-import-type Releve from LireReleve
 *
 * @phpstan-type Ligne array{cle:string,rubrique:string,champ:string,fiche:?string,releve:string,pareil:bool,choix:?string,geste:string,note:?string}
 */
final class RapprocherReleve
{
    /** En dessous, deux mesures de la même entrée. */
    private const METRES_PAREILS = 25;

    private const IDENTITE = ['name' => 'nom', 'kind' => 'type', 'acronym' => 'sigle'];

    private const IDENTITE_LUE = ['nom' => 'name', 'type' => 'kind', 'sigle' => 'acronym'];

    public function __construct(private ProposerRubrique $proposer) {}

    /**
     * @param  Releve  $lu
     * @return array{lignes:list<Ligne>,pareils:list<string>,modifiable:bool,version:string}
     */
    public function handle(array $lu, Campus $site): array
    {
        $ecole = $site->institution;
        $avant = $lu['avant'] ?? [];
        $cycles = $site->cycles()->actifs()->orderBy('cycle')->pluck('cycle')->all();
        $type = fn (?string $cle): ?string => SchoolReport::TYPES[$cle === 'non_indique' ? '' : $cle ?? ''] ?? null;
        $lignes = array_filter([
            $this->texte('nom', 'identite', 'Nom', $ecole->name, $lu['nom'], $avant['nom'] ?? null, 160),
            $this->texte('type', 'identite', 'Type', $type($ecole->kind), $type($lu['type']), $type($avant['type'] ?? null)),
            $this->texte('sigle', 'identite', 'Sigle', $ecole->acronym, $lu['sigle'], $avant['sigle'] ?? null, 24),
            $this->texte('repere', 'localisation', 'Repère', $site->landmark, $lu['repere'], $avant['repere'] ?? null, 250),
            $this->position($site, $lu),
            $this->visite($site, $lu),
            ...$this->niveaux($cycles, $lu),
            ...$this->equipements($site, $lu),
        ]);
        $lignes = $this->respecterEcole($lignes, $lu, $site);
        $attentes = array_filter(array_map(fn (string $rubrique): ?array => DemandeEnAttente::contenu(DemandeEnAttente::ouvertes($site->id, $rubrique)),
            ['identite' => 'identite', 'localisation' => 'localisation', 'enseignement' => 'enseignement', 'equipements' => 'equipements']));
        $lignes = $this->montrerAttente($lignes, $attentes, $lu, $site, $cycles);
        $modifiable = $site->isActive();

        return [
            'modifiable' => $modifiable,
            'lignes' => $modifiable ? array_values(array_filter($lignes, fn (array $l): bool => ! $l['pareil'])) : [],
            'pareils' => array_column(array_filter($lignes, fn (array $l): bool => $l['pareil']), 'champ'),
            // La personne a choisi devant ces valeurs-là : si l'une change entre-temps, elle relit.
            'version' => hash('sha256', json_encode([
                $ecole->only(['name', 'kind', 'acronym']), $site->only(['city', 'district', 'neighbourhood', 'landmark', 'latitude', 'longitude', 'position_source', 'facts']),
                $site->surveyed_at?->toIso8601String(), $cycles, $attentes,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @param  Releve  $lu
     * @param  array<string,string>  $choix
     */
    public function demander(User $acteur, SchoolReport $item, array $lu, Campus $site, array $choix, ?string $version): void
    {
        if ($choix === []) {
            return;
        }
        $rapprochement = $this->handle($lu, $site);
        if ($version !== $rapprochement['version']) {
            throw ValidationException::withMessages(['version_fiche' => 'La fiche ou une demande en attente a changé depuis l’affichage : relis la comparaison.']);
        }
        $retenues = [];
        foreach ($rapprochement['lignes'] as $ligne) {
            if ($ligne['choix'] !== null && ($choix[$ligne['cle']] ?? null) === 'remplacer') {
                $retenues[$ligne['rubrique']][] = $ligne['cle'];
            }
        }
        foreach ($retenues as $rubrique => $cles) {
            $champs = match ($rubrique) {
                'identite' => array_intersect_key(['name' => $lu['nom'], 'kind' => $lu['type'], 'acronym' => $lu['sigle']], array_intersect(self::IDENTITE, $cles)),
                'localisation' => $this->lieu($item, $lu, $site, $cles),
                'enseignement' => $this->cycles($lu, $site, $cles),
                default => $this->faits($lu, $cles),
            };
            $this->proposer->enregistrer($acteur, $site->id, $rubrique, null, $champs + self::provenance($item, $lu), surPlace: true);
        }
    }

    /** @param Releve $lu
     * @return array<string,string>
     */
    public static function provenance(SchoolReport $item, array $lu): array
    {
        return ['source_origin' => 'relais', 'source_label' => $lu['source'], 'source_reference' => self::reference($item), 'source_date' => $lu['jour']];
    }

    /** Relie une demande, ou une première publication, au relevé dont elle vient. Jamais publiée. */
    public static function reference(SchoolReport $item): string
    {
        return 'Relevé '.$item->id;
    }

    /** @return Ligne|null */
    private function texte(string $cle, string $rubrique, string $champ, ?string $fiche, ?string $releve, ?string $avant, int $max = 255): ?array
    {
        if ($releve === null) {
            return null;
        }
        $memes = fn (?string $a, ?string $b): bool => TexteRecherche::normaliser((string) $a) === TexteRecherche::normaliser((string) $b);
        $ligne = $this->ligne($cle, $rubrique, $champ, $fiche, $releve, $memes($fiche, $releve), $avant !== null && $memes($fiche, $avant));

        return mb_strlen($releve) <= $max ? $ligne
            : ['choix' => null, 'note' => 'Trop long pour la fiche ('.$max.' caractères au plus) : à reprendre depuis la page de l’école.'] + $ligne;
    }

    /** @return Ligne */
    private function ligne(string $cle, string $rubrique, string $champ, ?string $fiche, string $releve, bool $pareil, bool $reprise = false, ?string $note = null, string $geste = 'Remplacer'): array
    {
        $vide = blank($fiche);

        return [
            'cle' => $cle, 'rubrique' => $rubrique, 'champ' => $champ, 'fiche' => $vide ? null : $fiche, 'releve' => $releve, 'pareil' => $pareil,
            // Sans choix, la fiche garde ce qu'elle dit. Une correction reprend ce que le même relais avait écrit.
            'choix' => $vide || $reprise ? 'remplacer' : 'garder',
            'geste' => $vide ? 'Ajouter' : $geste, 'note' => $note,
        ];
    }

    /** @param Releve $lu
     * @return Ligne|null
     */
    private function position(Campus $site, array $lu): ?array
    {
        if ($lu['position'] === null) {
            return null;
        }
        $fiche = $site->latitude === null || $site->longitude === null ? null : ['latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude];
        $metres = $fiche ? LireReleve::metres($fiche, $lu['position']) : null;
        $avant = $lu['avant']['position'] ?? null;

        return $this->ligne('position', 'localisation', 'Position',
            $fiche ? implode(', ', $fiche).' · '.(ContenuRubrique::SOURCES_POSITION[$site->position_source ?? ''] ?? 'Origine non précisée') : null,
            implode(', ', $lu['position']).($lu['precision'] === null ? '' : ' · à '.round($lu['precision']).' m près'),
            $metres !== null && $metres <= self::METRES_PAREILS,
            $lu['visite_type'] === 'correction' && $fiche && $avant && LireReleve::metres($fiche, $avant) <= self::METRES_PAREILS,
            $metres === null ? null : 'À '.LireReleve::distance($metres).' l’une de l’autre.');
    }

    /** Une visite plus ancienne que celle de la fiche ne se propose pas.
     * @param  Releve  $lu
     * @return Ligne|null
     */
    private function visite(Campus $site, array $lu): ?array
    {
        [$fiche, $releve] = [Enseignement::date($site->surveyed_at), Enseignement::date($lu['visite'])];
        if ($releve === null || ($fiche !== $releve && $site->surveyed_at?->isAfter($lu['visite']))) {
            return null;
        }

        return $this->ligne('visite', 'localisation', 'Visite sur place', $fiche, $releve, $fiche === $releve, true);
    }

    /**
     * Un relais n'a pas forcément tout vu : seule une correction peut retirer un niveau.
     *
     * @param  list<string>  $cycles
     * @param  Releve  $lu
     * @return list<Ligne>
     */
    private function niveaux(array $cycles, array $lu): array
    {
        $correction = $lu['visite_type'] === 'correction';
        $lignes = [];
        foreach ($lu['niveaux'] === [] ? [] : Enseignement::CYCLES as $cle => $libelle) {
            [$fiche, $releve] = [in_array($cle, $cycles, true), in_array($cle, $lu['niveaux'], true)];
            if (! $releve && ! ($fiche && $correction)) {
                continue;
            }
            $lignes[] = $this->ligne('niveau_'.$cle, 'enseignement', 'Niveau '.$libelle, $fiche ? 'Présent' : null, $releve ? 'Présent' : 'Retiré par le relais', $fiche && $releve,
                in_array($cle, $lu['avant']['niveaux'] ?? [], true), geste: 'Retirer');
        }

        return $lignes;
    }

    /** @param Releve $lu
     * @return list<Ligne>
     */
    private function equipements(Campus $site, array $lu): array
    {
        $faits = array_column($site->facts ?? [], null, 'key');
        $lignes = [];
        foreach ($lu['equipements'] as $cle => $etat) {
            $fait = $faits[$cle] ?? null;
            $actuel = $fait ? ElementRubrique::etatEquipement($fait) : null;
            $releve = ContenuRubrique::ETATS_EQUIPEMENT[$etat];
            $lignes[] = $this->ligne('equipement_'.$cle, 'equipements', ContenuRubrique::EQUIPEMENTS[$cle],
                $actuel === ContenuRubrique::ETATS_EQUIPEMENT['non_precise'] ? null : $actuel, $releve, $actuel === $releve,
                $lu['visite_type'] === 'correction' && isset($lu['avant']['equipements'][$cle]) && ContenuRubrique::ETATS_EQUIPEMENT[$lu['avant']['equipements'][$cle]] === $actuel,
                $actuel === null || blank($fait['observed_on'] ?? null) ? null
                    : 'Sur la fiche : '.(ElementRubrique::SOURCES[$fait['source'] ?? ''] ?? 'origine non précisée').', le '.Enseignement::date($fait['observed_on']).'.');
        }

        return $lignes;
    }

    /**
     * Ce que l'école a écrit ou confirmé depuis la visite reste, sauf choix contraire.
     *
     * @param  array<int,Ligne>  $lignes
     * @param  Releve  $lu
     * @return array<int,Ligne>
     */
    private function respecterEcole(array $lignes, array $lu, Campus $site): array
    {
        $depuis = $lu['visite'] ?? $lu['pris_le'];
        $recentes = CampusSectionProposal::query()->whereNotNull('membership_id')->whereNotNull('published_at')
            ->where('institution_id', $site->institution_id)->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('section', 'identite'))
            ->when($depuis, fn ($q) => $q->where('created_at', '>=', $depuis))
            ->orderBy('published_at')->get(['section', 'published_at', 'confirmation_due_at'])->keyBy('section');

        return array_map(function (array $ligne) use ($recentes): array {
            $derniere = $recentes->get($ligne['rubrique']);
            if ($derniere === null || $ligne['choix'] === null || $ligne['cle'] === 'visite') {
                return $ligne;
            }

            return ['choix' => 'garder', 'note' => ($derniere->assistee() ? 'L’école a confirmé cette rubrique' : 'L’école a mis cette rubrique à jour elle-même')
                .', en ligne depuis le '.Enseignement::date($derniere->published_at).'.'] + $ligne;
        }, $lignes);
    }

    /**
     * Une demande de NTanova attend déjà pour la même information : la ligne dit ce qu'elle porte, et rien ne la remplace d'office.
     *
     * @param  array<int,Ligne>  $lignes
     * @param  array<string,array<string,mixed>>  $attentes  Ce que dit la dernière demande de chaque rubrique.
     * @param  Releve  $lu
     * @param  list<string>  $cycles
     * @return array<int,Ligne>
     */
    private function montrerAttente(array $lignes, array $attentes, array $lu, Campus $site, array $cycles): array
    {
        return array_map(function (array $ligne) use ($attentes, $lu, $site, $cycles): array {
            $attente = $attentes[$ligne['rubrique']] ?? null;
            $dit = $attente === null || $ligne['choix'] === null ? null : $this->ditEnAttente($ligne, $attente, $site, $cycles);
            if ($dit === null) {
                return $ligne;
            }
            $pareil = $ligne['cle'] === 'position'
                ? $attente['latitude'] !== null && LireReleve::metres(['latitude' => (float) $attente['latitude'], 'longitude' => (float) $attente['longitude']], $lu['position']) <= self::METRES_PAREILS
                : TexteRecherche::normaliser($dit) === TexteRecherche::normaliser($ligne['releve']);
            // La fiche peut être vide : c'est la demande en attente qui laisserait sa place.
            $geste = $ligne['geste'] === 'Ajouter' && ! $pareil ? 'Remplacer' : $ligne['geste'];

            return ['choix' => 'garder', 'geste' => $geste, 'note' => trim($ligne['note'].' '.($pareil
                ? 'Une demande attend déjà et dit la même chose : tu peux garder.'
                : 'Une demande attend déjà et dit : « '.rtrim($dit, ' .').' ». « '.$geste.' » prendra sa place.'))] + $ligne;
        }, $lignes);
    }

    /**
     * Ce que la demande veut changer sur cette ligne ; rien quand elle laisse la fiche telle quelle.
     *
     * @param  Ligne  $ligne
     * @param  array<string,mixed>  $attente
     * @param  list<string>  $cycles
     */
    private function ditEnAttente(array $ligne, array $attente, Campus $site, array $cycles): ?string
    {
        $ecole = $site->institution;
        $cle = $ligne['cle'];
        $element = str_contains($cle, '_') ? explode('_', $cle, 2)[1] : '';
        $faits = fn (array $lignes): array => array_column($lignes, null, 'key');
        $fait = fn (?array $f): ?string => $f === null ? null : implode(' · ', array_filter([ElementRubrique::etatEquipement($f), $f['note'] ?? null]));
        $type = fn (?string $kind): ?string => SchoolReport::TYPES[$kind ?? ''] ?? null;
        $lieu = fn (mixed $latitude, mixed $longitude): ?string => $latitude === null || $longitude === null ? null : (float) $latitude.', '.(float) $longitude;
        $present = fn (array $liste): string => in_array($element, $liste, true) ? 'Présent' : 'Retiré';
        // Un champ absent de la demande ne change rien.
        [$fiche, $dit] = match (true) {
            isset(self::IDENTITE_LUE[$cle]) => array_key_exists(self::IDENTITE_LUE[$cle], $attente)
                ? array_map($cle === 'type' ? $type : fn (?string $v): ?string => $v, [$ecole->{self::IDENTITE_LUE[$cle]}, $attente[self::IDENTITE_LUE[$cle]]]) : [null, null],
            $cle === 'repere' => [$site->landmark, $attente['landmark']],
            $cle === 'position' => [$lieu($site->latitude, $site->longitude), $lieu($attente['latitude'], $attente['longitude'])],
            $cle === 'visite' => isset($attente['surveyed_at']) ? [Enseignement::date($site->surveyed_at), Enseignement::date($attente['surveyed_at'])] : [null, null],
            $ligne['rubrique'] === 'enseignement' => [$present($cycles), $present($attente['cycles'])],
            default => match (true) {
                isset($faits($attente['facts'])[$element]) => [$fait($faits($site->facts ?? [])[$element] ?? null), $fait($faits($attente['facts'])[$element])],
                isset($faits($attente['retires'])[$element]) => [null, 'Ne plus afficher'],
                default => [null, null],
            },
        };

        return (string) $fiche === (string) $dit ? null : ($dit ?: 'non renseigné');
    }

    /**
     * @param  Releve  $lu
     * @param  list<string>  $cles
     * @return array<string,mixed>
     */
    private function lieu(SchoolReport $item, array $lu, Campus $site, array $cles): array
    {
        $lieu = $site->only(['city', 'district', 'neighbourhood', 'landmark', 'latitude', 'longitude', 'position_source']);
        $lieu['city'] ??= $item->city;
        if (blank($lieu['city'])) {
            throw ValidationException::withMessages(['choix' => 'La ville de cette fiche n’est pas renseignée : complète-la avant d’y reporter le repère, la position ou la visite.']);
        }
        if (in_array('repere', $cles, true)) {
            $lieu['landmark'] = $lu['repere'];
        }
        if (in_array('position', $cles, true)) {
            $lieu = [...$lieu, ...$lu['position'], 'position_source' => 'relais', 'located_at' => ($lu['visite'] ?? $lu['pris_le'])?->toIso8601String()];
        }

        return $lieu + (in_array('visite', $cles, true) ? ['surveyed_at' => $lu['visite']->toIso8601String()] : []);
    }

    /**
     * @param  Releve  $lu
     * @param  list<string>  $cles
     * @return array<string,mixed>
     */
    private function cycles(array $lu, Campus $site, array $cles): array
    {
        $voulus = $site->cycles()->actifs()->pluck('cycle')->all();
        foreach ($cles as $cle) {
            $cycle = substr($cle, strlen('niveau_'));
            $voulus = in_array($cycle, $lu['niveaux'], true) ? [...$voulus, $cycle] : array_diff($voulus, [$cycle]);
        }

        return ['cycles' => array_values(array_intersect(array_keys(Enseignement::CYCLES), $voulus)), 'declared_on' => $lu['jour']];
    }

    /**
     * @param  Releve  $lu
     * @param  list<string>  $cles
     * @return array<string,mixed>
     */
    private function faits(array $lu, array $cles): array
    {
        $retenus = array_filter($lu['equipements'], fn (string $cle): bool => in_array('equipement_'.$cle, $cles, true), ARRAY_FILTER_USE_KEY);

        return ['observed_on' => $lu['jour'], 'equipements' => array_map(fn (string $etat): array => ['value' => $etat], $retenus)];
    }
}
