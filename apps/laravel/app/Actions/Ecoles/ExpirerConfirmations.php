<?php

namespace App\Actions\Ecoles;

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use Illuminate\Support\Facades\DB;

final class ExpirerConfirmations
{
    public function __construct(private ContenuRubrique $contenu) {}

    /**
     * Ferme les corrections restées sans réponse : la page garde ce qu'elle disait. Chacune est verrouillée et relue,
     * une réponse donnée entre-temps n'est pas touchée.
     *
     * @return int Le nombre de corrections fermées.
     */
    public function handle(): int
    {
        $fermees = 0;
        foreach ([CampusSectionProposal::class, ProgramProposal::class, CampusPublicationProposal::class] as $modele) {
            $modele::query()->sansReponse()->pluck('id')->each(function (string $id) use ($modele, &$fermees): void {
                DB::transaction(function () use ($modele, $id, &$fermees): void {
                    $item = $modele::query()->sansReponse()->lockForUpdate()->find($id);
                    if ($item === null) {
                        return;
                    }
                    $item->status = 'sans_reponse';
                    $item->revision++;
                    $item->save();
                    $item->tracer(null, 'expirer');
                    if ($item instanceof CampusSectionProposal) {
                        $this->contenu->nettoyerFichiersTemporaires($item);
                    }
                    $fermees++;
                });
            });
        }

        return $fermees;
    }
}
