<?php

namespace App\Actions\Fortify;

use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Session;

/** En démonstration, présenter uniquement le lien effectivement remis au SMTP depuis cet onglet ou ce navigateur. */
final class CourrierLocal
{
    public function handle(MessageSent $envoi): void
    {
        if (! config('espaces.simulation') || config('mail.default') !== 'smtp' || ! request()->hasSession()) {
            return;
        }
        $html = $envoi->message->getHtmlBody() ?? '';
        preg_match_all('~href="([^"]+)"~', $html, $liens);
        foreach ($liens[1] as $attribut) {
            $lien = html_entity_decode($attribut, ENT_QUOTES | ENT_HTML5);
            foreach (['/email/verify/' => 'Confirmer mon adresse', '/reset-password/' => 'Choisir un nouveau mot de passe',
                '/mon-compte/adresse/' => 'Confirmer ma nouvelle adresse'] as $prefixe => $titre) {
                if (str_starts_with($lien, config('app.url').$prefixe)) {
                    Session::put('demonstration.courrier', [
                        'titre' => $titre, 'lien' => $lien, 'date' => now()->timestamp,
                        'adresse' => $envoi->message->getTo()[0]->getAddress(),
                    ]);

                    return;
                }
            }
        }
    }
}
