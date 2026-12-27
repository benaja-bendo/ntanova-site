<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** NTanova a répondu à une demande de représentation. Le courriel dit quoi faire ; la question ou le motif se lisent dans le compte. */
class ReponseRepresentation extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public string $etablissement, public bool $refus)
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
        $message = (new MailMessage)->greeting('Bonjour,');

        return ($this->refus
            ? $message->subject('Réponse à votre demande pour une école')
                ->line('NTanova a répondu à votre demande pour « '.$this->etablissement.' ». Elle n’a pas été acceptée.')
                ->line('La raison est dans votre compte. Vous pouvez refaire une demande si quelque chose a changé.')
            : $message->subject('NTanova a une question sur votre demande')
                ->line('Votre demande pour « '.$this->etablissement.' » attend une précision de votre part.')
                ->line('Répondez depuis votre compte : la vérification reprendra ensuite.'))
            ->action($this->refus ? 'Lire la réponse' : 'Répondre', route('representation.index'));
    }
}
