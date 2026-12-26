<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Support\TelephoneCongo;
use Illuminate\Support\Collection;

/** Le numéro que lit une famille : celui donné par l'école, sinon celui de l'enseigne. Un seul choix, pour une page comme pour une liste d'écoles. */
final readonly class NumeroPublic
{
    public function __construct(private NumeroEnseigne $enseigne) {}

    /**
     * @param  ?string  $accord  Le numéro d'un accord qui vaut aujourd'hui.
     * @param  Collection<int, CampusSectionProposal>  $retraits
     * @param  Collection<int, CampusSectionProposal>|null  $remplaces  Déjà lus pour toute une liste, ou relus pour ce site.
     * @return array{autorise: ?string, enseigne: ?string}
     */
    public function choisir(Campus $site, ?string $accord, Collection $retraits, ?Collection $remplaces = null): array
    {
        $donne = $site->public_phone_agreed_on && $site->public_phone && ! $this->bloque($site->public_phone, $retraits) ? '+'.$site->public_phone : null;
        $repli = $this->enseigne->public($site, $retraits, $remplaces);

        return ['autorise' => $accord !== null && ! $this->bloque($accord, $retraits) ? $accord : $donne, 'enseigne' => $repli === null ? null : '+'.$repli];
    }

    /** Un retrait urgent cache ce numéro, d'où qu'il vienne.
     * @param  Collection<int, CampusSectionProposal>  $retraits */
    public function bloque(?string $numero, Collection $retraits): bool
    {
        return $retraits->contains(fn (CampusSectionProposal $retrait): bool => TelephoneCongo::memesNumeros($retrait->target_key, $numero));
    }

    /**
     * Les écoles dont la page ne montre aucun numéro : trois lectures, quel que soit leur nombre.
     *
     * @param  Collection<int, Campus>  $sites
     * @return list<string>
     */
    public function absents(Collection $sites): array
    {
        $ids = array_values($sites->map(fn (Campus $site): string => $site->id)->all());
        $accords = PublicationAgreement::query()->affiches()->whereIn('campus_id', $ids)->where('section', 'telephone')->get()
            ->reject(fn (PublicationAgreement $accord): bool => $accord->expire())
            ->mapWithKeys(fn (PublicationAgreement $accord): array => [$accord->campus_id => $accord->lignes()[0] ?? null]);
        $retraits = $this->enseigne->retraitsPour($ids)->groupBy('campus_id');
        $remplaces = $this->enseigne->remplacesPour($ids)->groupBy('campus_id');

        return array_values($sites->filter(fn (Campus $site): bool => array_filter($this->choisir($site, $accords[$site->id] ?? null,
            $retraits[$site->id] ?? collect(), $remplaces[$site->id] ?? collect())) === [])->map(fn (Campus $site): string => $site->id)->all());
    }
}
