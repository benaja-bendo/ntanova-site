<?php

namespace App\Console\Commands;

use App\Actions\Exploitation\VerifierServeur as Controle;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('serveur:verifier')]
#[Description('Dire ce qui est prêt et ce qui manque avant d’ouvrir le vrai serveur, sans montrer de secret.')]
final class VerifierServeur extends Command
{
    public function handle(Controle $controle): int
    {
        $pieces = $controle->handle();
        foreach ($pieces as $piece => $manques) {
            $this->line($manques === [] ? "<info>Prêt</info> · $piece" : "<comment>Il manque</comment> · $piece");
            foreach ($manques as $manque) {
                $this->line('  → '.$manque);
            }
        }

        $total = count(array_filter($pieces));
        $this->newLine();
        $this->line($total === 0 ? 'Tout est prêt.' : $total.($total > 1 ? ' pièces' : ' pièce').' à compléter avant d’ouvrir.');
        $this->line('Ce contrôle ne voit pas si un e-mail arrive vraiment, si Google accepte la connexion, si une sauvegarde se relit,');
        $this->line('ni si le serveur web accepte une photo de 12 Mo (upload_max_filesize=12M, post_max_size=16M).');

        return $total === 0 ? self::SUCCESS : self::FAILURE;
    }
}
