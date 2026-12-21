<?php

namespace App\Console\Commands;

use App\Actions\Exploitation\PurgerDonneesEchues;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('donnees:purger')]
#[Description('Efface les journaux relais, échanges clos/retirés et jetons expirés (loi 29-2019)')]
final class PurgerDonnees extends Command
{
    public function handle(PurgerDonneesEchues $action): int
    {
        $bilan = $action->handle();

        $this->info(sprintf(
            'Purge effectuée · diagnostics relais : %d, questions écoles : %d, connexions : %d, autorisations : %d, jetons : %d',
            $bilan['diagnostics_relais'],
            $bilan['questions_ecoles'],
            $bilan['connexions_navigateur'],
            $bilan['autorisations_navigateur'],
            $bilan['jetons_mot_de_passe'],
        ));

        return self::SUCCESS;
    }
}
