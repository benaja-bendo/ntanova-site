<?php

namespace App\Actions\Recherche;

use Illuminate\Support\Facades\DB;

/** Combien de sites publiés répondent aux mots cherchés, ville par ville. */
final readonly class CompterParVille
{
    public function __construct(private ChercherSites $recherche, private CorrigerRecherche $correction) {}

    /**
     * Les critères de la liste, faute de frappe corrigée comprise : le nombre annoncé est celui que le lien ouvre.
     *
     * @return array<string,int> La ville, telle que la recherche la compare, et son nombre de sites.
     */
    public function pour(string $mots): array
    {
        if ($mots === '') {
            return [];
        }

        return array_map(fn (array $ville) => $ville['total'], $this->selon($this->correction->retenir(new Criteres(['q' => $mots]))));
    }

    /**
     * Les villes qui répondent à ces critères, de la plus fournie à la moins fournie.
     *
     * @return array<string,array{nom:string,total:int}>
     */
    public function selon(Criteres $criteres): array
    {
        $zone = 'coalesce(city, department)';

        return DB::query()->fromSub($this->recherche->requete($criteres)->reorder()->toBase(), 'site')
            ->whereRaw("$zone is not null")
            ->selectRaw(TexteRecherche::sql($zone)." as cle, min($zone) as nom, count(*) as total")
            ->groupByRaw('1')->orderByDesc('total')->orderBy('nom')->get()
            ->mapWithKeys(fn (object $ville) => [$ville->cle => ['nom' => (string) $ville->nom, 'total' => (int) $ville->total]])->all();
    }
}
