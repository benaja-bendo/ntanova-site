<?php

namespace App\Notifications;

use App\Models\SchoolEnquiry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notification strictement neutre : aucun contenu de question, aucune réponse, aucune identité
 * ni coordonnée de l'autre partie ne transite par courriel (loi 29-2019, protection des mineurs).
 */
class AlerteDialogueEcole extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public string $enquiryId,
        public string $destinataireType,
        public string $etablissement,
        public string $sujetLibelle,
    ) {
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

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return SchoolEnquiry::query()->whereKey($this->enquiryId)->whereNull('withdrawn_at')->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($this->destinataireType === 'ecole') {
            return (new MailMessage)
                ->subject('Nouvelle question reçue sur NTanova')
                ->greeting('Bonjour,')
                ->line('Un visiteur a posé une question concernant « '.$this->etablissement.' ».')
                ->line('Sujet : '.$this->sujetLibelle.'.')
                ->line('Par confidentialité, le contenu du message n’est pas inclus dans ce courriel.')
                ->action('Ouvrir mon espace école', config('espaces.hotes') ? route('ecole.entree') : route('mon-compte'));
        }

        return (new MailMessage)
            ->subject('Réponse reçue à votre question sur NTanova')
            ->greeting('Bonjour,')
            ->line('L’établissement « '.$this->etablissement.' » a répondu à votre question.')
            ->line('Sujet : '.$this->sujetLibelle.'.')
            ->line('Par confidentialité, le contenu de la réponse n’est pas inclus dans ce courriel.')
            ->action('Consulter mes messages', route('dialogue.index'));
    }
}
