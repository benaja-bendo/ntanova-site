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
        $sites = $this->recherche->requete($this->correction->retenir(new Criteres(['q' => $mots])))->reorder()->toBase();

        return DB::query()->fromSub($sites, 'site')->whereNotNull('city')
            ->selectRaw(TexteRecherche::sql('city').' as cle, count(*) as total')
            ->groupByRaw('1')->pluck('total', 'cle')->map(fn ($total) => (int) $total)->all();
    }
}
