<?php

namespace App\Console\Commands;

use App\Actions\Invitations\ExpirerInvitationsEchues;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('invitations:expirer')]
#[Description('Marque expirées les invitations d’école dont la date limite est dépassée')]
class ExpirerInvitations extends Command
{
    public function handle(ExpirerInvitationsEchues $expiration): int
    {
        $this->info($expiration->handle().' invitation(s) marquée(s) comme expirée(s).');

        return self::SUCCESS;
    }
}
