<?php

namespace App\Actions\Messages;

use App\Mail\AlerteMessage;
use App\Models\PublicRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

final readonly class Alerter
{
    public function __construct(private Entretien $entretien) {}

    public function handle(): int
    {
        $adresse = config('contributions.alerte');
        if (! filter_var($adresse, FILTER_VALIDATE_EMAIL)) {
            return 0;
        }
        $total = 0;
        for ($i = 0; $i < 40; $i++) {
            $message = $this->reserver();
            if (! $message) {
                break;
            }
            try {
                $remis = Mail::to($adresse)->send(new AlerteMessage($message->id)) !== null;
            } catch (Throwable) {
                // Ne pas mettre les données du transport ou son destinataire dans le journal.
                $remis = false;
            }
            $delai = match ($message->notice_attempts) {
                1 => 5,2 => 30,3 => 120,4 => 360,default => null
            };
            $actualise = PublicRequest::query()->whereKey($message->id)->where('notice_lease', $message->notice_lease)
                ->whereNotIn('state', ['indesirable', 'close'])->update([
                    'notice_lease' => null, 'notice_error' => $remis ? null : 'transport',
                    'notice_due_at' => ! $remis && $delai ? now()->addMinutes($delai) : null,
                    'notified_at' => $remis ? now() : null,
                ]);
            if ($remis) {
                $total += $actualise;
            }
        }
        $this->entretien->passage('annonces');

        return $total;
    }

    /** Le verrou est libéré avant l'appel au transport. Le bail permet une reprise après interruption. */
    private function reserver(): ?PublicRequest
    {
        return DB::transaction(function () {
            $message = PublicRequest::query()->select(['id', 'notice_attempts', 'notice_first_at'])
                ->whereNull('notified_at')->whereNotIn('state', ['indesirable', 'close'])
                ->where('notice_due_at', '<=', now())->orderBy('notice_due_at')->orderBy('id')
                ->lock('for update skip locked')->first();
            if ($message) {
                $message->notice_lease = (string) Str::uuid();
                $message->notice_due_at = now()->addMinutes(15);
                $message->notice_first_at ??= now();
                $message->notice_attempts++;
                $message->save();
            }

            return $message;
        }, 3);
    }
}
