<?php

namespace App\Console\Commands;

use App\Actions\Ecoles\ExpirerConfirmations as Expiration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('confirmations:expirer')]
#[Description('Ferme les corrections qu’une école n’a pas confirmées dans les 30 jours')]
class ExpirerConfirmations extends Command
{
    public function handle(Expiration $expiration): int
    {
        $this->info($expiration->handle().' correction(s) restée(s) sans réponse.');

        return self::SUCCESS;
    }
}
