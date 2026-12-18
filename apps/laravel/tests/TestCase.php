<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Aucun appel réseau réel depuis un test ; les fichiers construits par Vite ne sont pas nécessaires.
        Http::preventStrayRequests();
        $this->withoutVite();
    }

    /**
     * Le client de test de Laravel passe l'adresse par url() puis retire la barre finale : il ne saurait demander
     * ni /ecoles/ ni /ecoles tels quels. Ici, l'adresse écrite dans le test est celle qui est demandée.
     */
    protected function prepareUrlForRequest($uri): string
    {
        $uri = $uri instanceof Uri ? $uri->value() : (string) $uri;

        if (Str::startsWith($uri, ['http://', 'https://'])) {
            return $uri;
        }

        return rtrim(url('/'), '/').'/'.ltrim($uri, '/');
    }
}
