<?php

namespace App\Actions\Pages;

use App\Exceptions\PageIllisible;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Support\SitePublic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Relire la page publique après une publication et noter ce qu'y voient les familles.
 *
 * @template T of PageProposal|ProgramProposal|CampusSectionProposal|CampusPublicationProposal|PublicationAgreement
 */
abstract class VerifierAffichage
{
    public function __construct(protected SitePublic $public) {}

    /** @param T $item */
    final public function handle(Model $item): bool
    {
        if (! $item->attendControle()) {
            return $item->estEnLigne();
        }
        $site = Campus::query()->publiques()->with('institution')->find($item->campus_id);
        $defaut = null;
        if ($site && $this->encoreEnLigne($item, $site)) {
            try {
                $defaut = $this->defaut($item, $site);
            } catch (PageIllisible $erreur) {
                $defaut = $erreur->getMessage();
            }
        }

        // La lecture se fait hors transaction : une publication, un retrait ou un autre contrôle passé entre-temps l'emporte.
        return DB::transaction(function () use ($item, $site, $defaut): bool {
            $actuel = Campus::query()->publiques()->with('institution')->lockForUpdate()->find($item->campus_id);
            $courant = $item->newQuery()->lockForUpdate()->find($item->getKey());
            if (! $courant || ! $courant->attendControle() || $courant->revision !== $item->revision || $courant->check_attempts !== $item->check_attempts) {
                return $courant?->estEnLigne() ?? false;
            }
            if (! $actuel || ! $this->encoreEnLigne($courant, $actuel)) {
                $this->remplacer($courant);

                return false;
            }
            if ($actuel->page_version !== $site?->page_version) {
                return false;
            }
            $courant->noterControle($defaut);

            return $courant->estEnLigne();
        }, 3);
    }

    /**
     * Ce que la demande a changé est-il toujours ce que NTanova affiche ?
     *
     * @param  T  $item
     */
    abstract protected function encoreEnLigne(Model $item, Campus $site): bool;

    /**
     * Ce qui manque sur la page servie, en mots pour le journal ; null si tout y est.
     *
     * @param  T  $item
     *
     * @throws PageIllisible
     */
    abstract protected function defaut(Model $item, Campus $site): ?string;

    /** @param T $item */
    protected function remplacer(Model $item): void
    {
        $item->status = 'remplacee';
        $item->revision++;
        $item->save();
        $item->tracer(null, 'remplacee');
    }
}
