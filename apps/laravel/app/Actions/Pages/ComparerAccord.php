<?php

namespace App\Actions\Pages;

use App\Actions\Recherche\TexteRecherche;
use App\Actions\Rubriques\ComparerRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\PublicationAgreement;
use App\Support\Enseignement;
use App\Support\TelephoneCongo;

/** Ce qu'un accord change sur la page, avec les mots que liront les familles : à relire avant de publier. */
final readonly class ComparerAccord
{
    public function __construct(private PresenterSite $presenter) {}

    /** @return array{sens:string,titres:array{avant:string,apres:string,retrait:string,vide:string},lignes:list<array{champ:string,avant:string|list<string>|null,apres:string|list<string>|null}>,dates:array{avant:string,apres:string}|null,notes:list<string>} */
    public function handle(PublicationAgreement $item, Campus $site): array
    {
        $page = $this->presenter->handle($site, []);
        $mention = 'Publication autorisée le '.Enseignement::date($item->jour());
        [$lignes, $dates, $quittent] = $item->section === RubriquePublique::Frais
            ? $this->frais($item, $site, $page, $mention)
            : $this->telephone($item, $page, $mention);
        $sens = array_filter(array_column($lignes, 'avant')) === [] ? 'ajouter' : 'changer';
        $notes = [];
        if ($quittent > 0) {
            $notes[] = $quittent === 1 ? '1 tarif ne figurera plus sur la page.' : $quittent.' tarifs ne figureront plus sur la page.';
        }
        if (isset($item->payload['fin'])) {
            $notes[] = 'Quittera la page après le '.Enseignement::date($item->payload['fin']).'.';
        }

        return [
            'sens' => $sens,
            'titres' => ['apres' => 'Après la publication'] + ComparerRubrique::titres($site, true, $sens),
            'lignes' => array_values(array_filter($lignes, fn (array $ligne): bool => $ligne['avant'] !== $ligne['apres'])),
            'dates' => $dates,
            'notes' => $notes,
        ];
    }

    /**
     * Les tarifs en ligne, écrits comme des lignes de grille : pour repartir d'eux sans tout ressaisir.
     *
     * @return list<array<string,mixed>>
     */
    public static function grilleEnLigne(Campus $site): array
    {
        $accord = PublicationAgreement::query()->affiches()->where('campus_id', $site->id)->where('section', RubriquePublique::Frais)->first();
        if ($accord !== null && ! $accord->expire()) {
            return $accord->payload['tarifs'];
        }

        return $site->fees()->actifs()->orderBy('id')->get()->map(fn (CampusFee $tarif): array => $tarif->ligne())->values()->all();
    }

    /**
     * @param  array<string,mixed>  $page
     * @return array{list<array{champ:string,avant:list<string>|null,apres:list<string>}>, array{avant:string,apres:string}|null, int}
     */
    private function frais(PublicationAgreement $item, Campus $site, array $page, string $mention): array
    {
        $enLigne = $page['rubriques']['frais'] ?? null;
        $avant = $enLigne['lignes'] ?? $page['frais']->map(fn (CampusFee $tarif): string => $tarif->texte())->values()->all();
        $ancienne = $enLigne ? 'Publication autorisée le '.Enseignement::date($enLigne['date']) : '';

        return [
            [['champ' => 'Tarifs', 'avant' => array_map(FraisPublics::lue(...), $avant) ?: null, 'apres' => array_map(FraisPublics::lue(...), $item->lignes())]],
            $ancienne === $mention ? null : ['avant' => $ancienne, 'apres' => $mention],
            count(array_diff($this->reperes(self::grilleEnLigne($site)), $this->reperes($item->payload['tarifs']))),
        ];
    }

    /**
     * Ce que désigne chaque tarif, sans son montant : un prix qui change reste le même tarif.
     *
     * @param  list<array<string,mixed>>  $grille
     * @return list<string>
     */
    private function reperes(array $grille): array
    {
        return array_map(fn (array $ligne): string => implode('|', [$ligne['cycle'], TexteRecherche::normaliser((string) ($ligne['classe'] ?? '')), $ligne['periode']]), $grille);
    }

    /**
     * @param  array<string,mixed>  $page
     * @return array{list<array{champ:string,avant:string|null,apres:string|null}>, null, int}
     */
    private function telephone(PublicationAgreement $item, array $page, string $mention): array
    {
        return [[
            ['champ' => 'Numéro', 'avant' => TelephoneCongo::lisible($page['telephone']), 'apres' => TelephoneCongo::lisible($item->payload['numero'])],
            ['champ' => 'Mention sous le numéro', 'avant' => $page['telephone'] ? $page['sourceTelephone'] : null, 'apres' => $mention.'.'],
        ], null, 0];
    }
}
