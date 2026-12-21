<?php

namespace App\Console\Commands;

use App\Actions\Messages\Entretien;
use Illuminate\Console\Command;

class PurgerMessages extends Command
{
    protected $signature = 'messages:purger';

    protected $description = 'Efface les demandes publiques échues et les compteurs d’envoi expirés';

    public function handle(Entretien $entretien): int
    {
        $this->info('Demandes effacées · '.$entretien->purger());

        return self::SUCCESS;
    }
}
