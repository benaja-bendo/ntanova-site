<?php

namespace App\Actions\Identite;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Client;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;

/**
 * Un client Socialite par hôte. Le serveur de ressources et le serveur OAuth sont
 * dans le même processus, donc aucun jeton ne franchit la frontière HTTP.
 */
final class ClientEspace extends AbstractProvider
{
    public function __construct(Request $requete, public readonly Client $client)
    {
        parent::__construct($requete, (string) $client->getKey(), '', $client->redirect_uris[0]);
        $this->enablePKCE()->setScopes(['connexion']);
    }

    public static function nom(string $espace): string
    {
        return 'NTanova '.config('espaces.hotes.'.$espace);
    }

    public static function pour(Request $request, string $espace): self
    {
        abort_unless(in_array($espace, ['ecole', 'relais'], true), 400);
        $client = Client::query()->where('name', self::nom($espace))->where('revoked', false)->first();
        abort_unless($client && $client->redirect_uris === [route($espace.'.retour')]
            && $client->grant_types === ['authorization_code'], 503);

        return new self($request, $client);
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase(route('connexion.autoriser'), $state);
    }

    protected function getTokenUrl(): string
    {
        return config('app.url').'/oauth/token';
    }

    /** @return array<string,mixed> */
    public function getAccessTokenResponse($code): array
    {
        $champs = $this->getTokenFields($code);
        unset($champs['client_secret']);
        $requete = (new ServerRequest('POST', $this->getTokenUrl()))->withParsedBody($champs);
        $reponse = app(AuthorizationServer::class)->respondToAccessTokenRequest($requete, new Response);

        return json_decode((string) $reponse->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{id:string} */
    protected function getUserByToken($token): array
    {
        $requete = (new ServerRequest('GET', config('app.url').'/mon-compte'))->withHeader('Authorization', 'Bearer '.$token);
        $preuve = app(ResourceServer::class)->validateAuthenticatedRequest($requete);
        $jeton = $preuve->getAttribute('oauth_access_token_id');

        app(AccessTokenRepository::class)->revokeAccessToken($jeton);
        DB::table('oauth_refresh_tokens')->where('access_token_id', $jeton)->update(['revoked' => true]);

        if ($preuve->getAttribute('oauth_client_id') !== $this->clientId || $preuve->getAttribute('oauth_scopes') !== ['connexion']) {
            throw new InvalidStateException;
        }

        return ['id' => $preuve->getAttribute('oauth_user_id')];
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User)->map($user);
    }
}
