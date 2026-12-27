<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

/** NTanova a caché un numéro ou un visage sur une photo en ligne. Le courriel dit quelle photo, jamais ce qui s'y lisait. */
final class ZoneCacheeSurPhoto extends RetraitSurLaPage
{
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Une zone cachée sur une photo de votre école')
            ->greeting('Bonjour,')
            ->line('Sur la page de « '.$this->etablissement.' », NTanova a caché une partie de cette image : '.$this->quoi.'.')
            ->line('Elle laissait lire un numéro ou reconnaître une personne. L’image reste à la même place, et vous n’avez rien à confirmer.')
            ->line('Si ce changement vous surprend, dites-le à NTanova.')
            ->action('Ouvrir mon espace école', config('espaces.hotes') ? route('ecole.entree') : route('mon-compte'));
    }
}
