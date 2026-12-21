<?php

namespace App\Console\Commands;

use App\Actions\Messages\Alerter;
use Illuminate\Console\Command;

final class AlerterMessages extends Command
{
    protected $signature = 'messages:alerter';

    protected $description = 'Signale les nouvelles demandes publiques au destinataire configuré';

    public function handle(Alerter $action): int
    {
        $this->info('Alertes remises au transport · '.$action->handle());

        return self::SUCCESS;
    }
}
