<?php

namespace App\Notifications;

use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * NTanova a préparé une correction : l'école vient la lire dans son espace. Ni la rubrique ni le contenu ne partent par courriel.
 */
class CorrectionAConfirmer extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public string $siteId, public string $etablissement)
    {
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 1800];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** Rien n'attend plus sur ce site : le courriel ne part pas. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return CampusSectionProposal::query()->where('campus_id', $this->siteId)->where('status', 'a_confirmer')->exists()
            || ProgramProposal::query()->where('campus_id', $this->siteId)->where('status', 'a_confirmer')->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Une correction à confirmer sur NTanova')
            ->greeting('Bonjour,')
            ->line('NTanova a préparé une correction pour la page de « '.$this->etablissement.' ».')
            ->line('Rien ne change sur la page sans votre accord. Lisez-la dans votre espace, puis confirmez ou refusez.')
            ->line('Par confidentialité, son contenu n’est pas dans ce courriel.')
            ->action('Ouvrir mon espace école', config('espaces.hotes') ? route('ecole.entree') : route('mon-compte'));
    }
}
