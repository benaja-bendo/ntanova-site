<?php

declare(strict_types=1);

namespace App\Actions\Acces;

use App\Mail\CodeDeRecuperation;
use App\Metier\Acces\SecuriteDuCompte;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Timebox;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final readonly class DemanderRecuperation
{
    public function __construct(private SecuriteDuCompte $comptes, private Timebox $delai) {}

    public function handle(string $courriel): void
    {
        $this->delai->call(function () use ($courriel): void {
            $code = bin2hex(random_bytes(16));
            if (! str_ends_with($courriel, '@recette.invalid') || ! $this->comptes->demanderCode($courriel, $code)) {
                return;
            }
            try {
                Mail::mailer('recette')->to($courriel)->send(new CodeDeRecuperation($code));
            } catch (TransportExceptionInterface) {
                // Ne pas exposer l’existence du compte ni recopier le message SMTP dans les journaux.
                logger()->warning('Boîte de recette indisponible.');
            }
        }, 350000);
    }
}
