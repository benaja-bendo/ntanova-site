<?php

namespace App\Actions\Recherche;

use App\Models\Campus;
use App\Models\CampusProgram;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Une seule offre explicative, corrélée au site. Ne pas joindre séparément le cours, le diplôme et le rythme. */
final readonly class TrouverFormation
{
    public function __construct(private FiltrerTarifs $frais) {}

    /** @param Builder<Campus> $sites */
    public function appliquer(Builder $sites, Criteres $criteres, bool $connexes = false): void
    {
        $texte = $criteres->texte;
        $tarifs = $this->frais->autorises($sites, $criteres);
        if ($classe = $criteres->texte->classe) {
            $sites->where(function (Builder $choix) use ($classe, $tarifs): void {
                $choix->whereHas('fees', fn ($f) => $f->actifs()->where('cycle', 'primaire')->whereRaw("lower(replace(level_label,' ','')) = ?", [$classe]));
                foreach (['openings', 'class_sizes'] as $champ) {
                    $jour = now('Africa/Brazzaville')->toDateString();
                    $choix->orWhereRaw("(show_{$champ}_public and exists (select 1 from jsonb_array_elements({$champ}::jsonb) as info where info->>'cycle'='primaire' and lower(replace(info->>'level_label',' ','')) = ? and info->>'said_on' <= ?"
                        .($champ === 'openings' ? " and info->>'expires_on' >= ?" : '').'))', $champ === 'openings' ? [$classe, $jour, $jour] : [$classe, $jour]);
                }
                $choix->orWhereIn('campuses.id', array_keys($tarifs['*'] ?? []));
            });
        }
        $obligatoire = $texte->rythmes || $texte->serie || $texte->debut || $texte->langues()
            || Arr::hasAny($criteres->valeurs, ['domaine', 'diplome', 'serie', 'rythme']);
        if (! $texte->mots && ! $obligatoire) {
            if ($criteres->valeur('q') !== '' && ! $texte->cycles) {
                $sites->whereRaw('false');
            }
            $this->frais->appliquer($sites, $criteres, $tarifs);

            return;
        }
        $nom = TexteRecherche::sql("concat_ws(' ',ecole.name,ecole.acronym,campuses.label,campuses.city,campuses.district,campuses.neighbourhood,campuses.landmark,campuses.public_number)");
        $cours = TexteRecherche::sql("concat_ws(' ',title,domain_name,diploma,cycle,track)");
        $offre = CampusProgram::query()->actifs()->whereColumn('campus_programs.campus_id', 'campuses.id')
            ->select(['id', 'title', 'cycle', 'public_code', 'schedules', 'diploma', 'track', 'domain_name'])
            ->orderBy('title')->orderBy('public_code')->limit(1);
        if ($cycles = $criteres->cycles()) {
            $offre->whereIn('cycle', $cycles);
        }
        foreach (['diplome' => 'diploma', 'domaine' => 'domain', 'serie' => 'track'] as $cle => $colonne) {
            if ($valeurs = $criteres->choix($cle)) {
                $offre->whereIn($colonne, array_map('strtolower', $valeurs));
            }
        }
        if ($texte->serie) {
            $offre->where('track', $texte->serie);
        }
        if ($rythmes = $criteres->choix('rythme')) {
            $offre->where(function (Builder $filtre) use ($rythmes): void {
                foreach ($rythmes as $rythme) {
                    $filtre->orWhereJsonContains('schedules', $rythme);
                }
            });
        }
        foreach ($texte->rythmes as $rythme) {
            $offre->whereJsonContains('schedules', $rythme);
        }
        foreach ($texte->mots as $mot) {
            $offre->where(function (Builder $filtre) use ($cours, $nom, $mot, $texte): void {
                $filtre->whereRaw(...self::contient($cours, $mot));
                if (! in_array($mot, $texte->langues(), true)) {
                    $filtre->orWhereRaw(...self::contient($nom, $mot));
                }
            });
        }
        if ($texte->langues() && ! in_array('bilingue', $texte->mots, true)) {
            $bilingue = 'strpos('.TexteRecherche::sql('title').", 'bilingue') > 0";
            $offre->whereRaw($connexes ? $bilingue : "not ($bilingue)");
        }
        if ($texte->debut) {
            $this->groupeCompatible($offre, $texte);
        }

        // Si le nom seul suffit, ne pas afficher arbitrairement la première formation du catalogue.
        if (! $obligatoire) {
            $offre->where(function (Builder $filtre) use ($texte, $cours): void {
                foreach ($texte->mots as $mot) {
                    $filtre->orWhereRaw(...self::contient($cours, $mot));
                }
            });
        }
        $this->frais->appliquer($offre, $criteres, $tarifs, true);
        $sites->leftJoinLateral($offre, 'offre')
            ->addSelect(['offre.title as cours', 'offre.public_code as code_cours', 'offre.schedules as rythmes', 'offre.cycle as cycle_cours',
                'offre.diploma as diplome', 'offre.track as serie', 'offre.domain_name as domaine']);
        if ($texte->debut) {
            $sites->addSelect(['offre.groupe', 'offre.complet', 'offre.creneaux', 'offre.nom_groupe']);
        }
        $sites->where(function (Builder $resultat) use ($obligatoire, $texte, $nom, $criteres, $tarifs): void {
            $resultat->whereNotNull('offre.public_code');
            if (! $obligatoire) {
                $resultat->orWhere(function (Builder $site) use ($texte, $nom, $criteres, $tarifs): void {
                    $this->frais->appliquer($site, $criteres, $tarifs);
                    foreach ($texte->mots as $mot) {
                        $site->whereRaw(...self::contient($nom, $mot));
                    }
                });
            }
        });
    }

    /** Un mot de trois lettres au plus commence un mot : « eau » ne trouve pas « bureautique ».
     * @return array{string,array{string}}
     */
    private static function contient(string $texte, string $mot): array
    {
        return ["strpos(' ' || $texte, ?) > 0", [strlen($mot) <= 3 ? ' '.$mot : $mot]];
    }

    /** Toutes les séances obligatoires d’un même groupe doivent convenir.
     * @param  Builder<CampusProgram>  $offre
     */
    private function groupeCompatible(Builder $offre, TexteRecherche $texte): void
    {
        $incompatible = $texte->strict ? '<=' : '<';
        $offre->selectRaw("g->>'code' as groupe, g->>'full' as complet, g->'slots' as creneaux, g->>'title' as nom_groupe")
            ->crossJoin(DB::raw('lateral jsonb_array_elements(campus_programs.sessions) as seance(g)'))
            ->whereRaw("g->>'code' is not null and (g->>'ends_on' is null or g->>'ends_on' >= ?)", [now('Africa/Brazzaville')->toDateString()])
            ->whereRaw("jsonb_array_length(g->'slots') > 0 and not exists (
                select 1 from jsonb_array_elements(g->'slots') as creneau
                where creneau->>'start' is null or creneau->>'start' $incompatible ?
            )", [$texte->debut])
            ->reorder()->orderByRaw("coalesce(g->>'full','false'),title,public_code,g->>'code'");
    }
}
