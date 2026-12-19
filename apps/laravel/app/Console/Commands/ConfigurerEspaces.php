<?php

namespace App\Console\Commands;

use App\Actions\Identite\ClientEspace;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;

#[Signature('espaces:clients')]
#[Description('Enregistre une seule adresse de retour exacte par espace pour le flux code avec PKCE.')]
final class ConfigurerEspaces extends Command
{
    public function handle(ClientRepository $clients): int
    {
        if (! config('espaces.hotes') || (! str_starts_with(config('app.url'), 'https://') && ! config('espaces.simulation'))) {
            $this->error('Configurer les trois hôtes sécurisés.');

            return self::FAILURE;
        }
        foreach (['ecole', 'relais'] as $espace) {
            $nom = ClientEspace::nom($espace);
            $retour = route($espace.'.retour');
            $client = Client::query()->where('name', $nom)->first();
            if (! $client) {
                $client = $clients->createAuthorizationCodeGrantClient($nom, [$retour], confidential: false);
                $client->forceFill(['grant_types' => ['authorization_code']])->save();
            }
            if ($client->revoked || $client->redirect_uris !== [$retour] || $client->grant_types !== ['authorization_code']) {
                $this->error('Client indisponible ou adresse différente. Vérifier la configuration.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
