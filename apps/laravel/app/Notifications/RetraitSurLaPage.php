<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * NTanova a ôté une information de la page d'une école. Ni l'information ni la raison ne partent par courriel.
 */
class RetraitSurLaPage extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @param string $quoi « un numéro de téléphone », « une photo », « le mot de la direction » ou « des prix ». */
    public function __construct(public string $etablissement, public string $quoi)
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

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Un retrait sur la page de votre école')
            ->greeting('Bonjour,')
            ->line('NTanova a retiré '.$this->quoi.' de la page de « '.$this->etablissement.' ».')
            ->line('Le reste de la page ne change pas. Si ce retrait vous surprend, dites-le à NTanova.')
            ->line('Par confidentialité, le détail n’est pas dans ce courriel.')
            ->action('Ouvrir mon espace école', config('espaces.hotes') ? route('ecole.entree') : route('mon-compte'));
    }
}
