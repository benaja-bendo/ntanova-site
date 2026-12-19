<?php

namespace App\Actions\Fortify;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Laravel\Socialite\Two\GoogleProvider;

/** Une seule identité fictive, aucun accès réseau. Socialite produit et vérifie lui-même state. */
final class GoogleLocal extends GoogleProvider
{
    public function __construct(Request $request)
    {
        abort_unless(config('espaces.simulation'), 404);
        parent::__construct($request, 'simulation', 'simulation', route('google.retour'));
        $this->setHttpClient(new Client(['handler' => new MockHandler([
            new Response(200, [], '{"access_token":"fictif","expires_in":60}'),
            new Response(200, [], '{"sub":"simulation-001","email":"google@exemple.test","email_verified":true}'),
        ])]));
    }

    protected function getAuthUrl($state): string
    {
        $this->request->session()->put('simulation.expiration', now()->addMinute()->timestamp);

        return route('google.retour', ['state' => $state, 'code' => 'simulation']);
    }

    protected function hasInvalidState(): bool
    {
        return parent::hasInvalidState()
            || $this->request->session()->pull('simulation.expiration', 0) <= now()->timestamp
            || $this->request->input('code') !== 'simulation';
    }
}
