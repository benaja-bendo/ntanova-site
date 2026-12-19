<?php

namespace App\Actions\Invitations;

use App\Models\SchoolInvitation;
use Illuminate\Support\Facades\DB;

class ExpirerInvitationsEchues
{
    public function __construct(private ClotureInvitation $cloture) {}

    /**
     * Marque « expirées » les invitations en attente dont la date limite est dépassée.
     * Chacune est verrouillée et relue : une invitation acceptée entre-temps n'est pas touchée.
     *
     * @return int Le nombre d'invitations marquées.
     */
    public function handle(): int
    {
        $marquees = 0;

        SchoolInvitation::query()->overdue()->pluck('id')->each(function (string $id) use (&$marquees): void {
            DB::transaction(function () use ($id, &$marquees): void {
                $invitation = SchoolInvitation::query()->overdue()->lockForUpdate()->find($id);

                if ($invitation !== null) {
                    $this->cloture->expirer($invitation);
                    $marquees++;
                }
            });
        });

        return $marquees;
    }
}
