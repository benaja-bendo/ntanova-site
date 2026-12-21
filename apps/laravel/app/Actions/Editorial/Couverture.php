<?php

namespace App\Actions\Editorial;

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Support\Enseignement;

final class Couverture
{
    /** @return array<string,int> */
    public function niveaux(): array
    {
        $niveaux = Enseignement::NIVEAUX;
        $niveaux['M,P'] = [...$niveaux['M'], ...$niveaux['P']];
        $requete = CampusCycle::query()->actifs()->whereIn('campus_id', Campus::query()->publiques()->select('id'));
        foreach ($niveaux as $niveau => $cycles) {
            $marqueurs = implode(',', array_fill(0, count($cycles), '?'));
            $requete->selectRaw('count(distinct campus_id) filter (where cycle in ('.$marqueurs.')) as "'.$niveau.'"', $cycles);
        }

        return array_map('intval', (array) $requete->toBase()->first());
    }

    /** @return array<string,mixed> */
    public function handle(): array
    {
        $sites = Campus::query()->publiques();
        $statistiques = (clone $sites)->selectRaw(<<<'SQL'
            count(*) as total,
            count(distinct institution_id) as etablissements,
            count(*) filter (where surveyed_at is not null) as passages,
            count(*) filter (where origin = 'school') as declarations,
            count(*) filter (where latitude is not null and longitude is not null) as places,
            count(*) filter (where position_source = 'relais' and latitude is not null and longitude is not null) as situes_sur_place,
            count(*) filter (where jsonb_array_length(accreditations) > 0) as references,
            max(surveyed_at) as dernier_passage
            SQL)->toBase()->first();
        $villes = (clone $sites)->select('city')->selectRaw('count(*) as total')
            ->groupBy('city')->orderByDesc('total')->orderBy('city')->toBase()->get();
        $photos = (clone $sites)->whereHas('media', fn ($query) => $query->actifs()->whereIn('kind', ['cover', 'gallery', 'signboard']))->count();
        $formations = CampusProgram::query()->actifs()->whereIn('campus_id', $sites->select('id'))->count();
        $niveaux = $this->niveaux();
        unset($niveaux['M,P']);

        return [
            ...compact('statistiques', 'villes', 'niveaux', 'photos', 'formations'),
            'jour' => Enseignement::date(now()),
        ];
    }
}
