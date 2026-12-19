<?php

namespace Tests\Concurrence;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Un vrai serveur HTTP (le serveur intégré de PHP) lancé dans un processus séparé, sur la base de concurrence,
 * avec sessions et cache en base. Le client garde ses cookies d'une requête à l'autre, comme un navigateur.
 */
final class ServeurHttp
{
    private Client $client;

    private CookieJar $cookies;

    private function __construct(private InvokedProcess $processus, private string $url)
    {
        $this->cookies = new CookieJar;
        $this->client = new Client(['base_uri' => $url, 'cookies' => $this->cookies, 'allow_redirects' => false, 'http_errors' => false, 'timeout' => 30]);
    }

    /**
     * @param  array<string, string>  $environnement
     */
    public static function demarrer(array $environnement): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $numero, $message);
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
        fclose($socket);

        $processus = Process::path(public_path())
            ->env([...$environnement, 'APP_URL' => "http://127.0.0.1:$port"])
            ->timeout(300)
            ->quietly()
            ->start([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', "127.0.0.1:$port", base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')]);

        $limite = hrtime(true) + 15_000_000_000;

        while (! ($connexion = @fsockopen('127.0.0.1', $port, timeout: 1))) {
            if (! $processus->running() || hrtime(true) > $limite) {
                throw new RuntimeException("Le serveur HTTP de test n'a pas démarré.\n".$processus->output().$processus->errorOutput());
            }

            usleep(5_000);
        }

        fclose($connexion);

        return new self($processus, "http://127.0.0.1:$port");
    }

    public function arreter(): void
    {
        if ($this->processus->running()) {
            $this->processus->signal(SIGTERM);
            $this->processus->wait();
        }
    }

    /**
     * Un nouveau « navigateur » : ses cookies ne sont pas ceux des autres clients.
     */
    public function nouveauClient(): self
    {
        $autre = clone $this;
        $autre->cookies = new CookieJar;
        $autre->client = new Client(['base_uri' => $this->url, 'cookies' => $autre->cookies, 'allow_redirects' => false, 'http_errors' => false, 'timeout' => 30]);

        return $autre;
    }

    public function get(string $chemin): ResponseInterface
    {
        return $this->client->get($chemin);
    }

    /**
     * @param  array<string, mixed>  $champs
     */
    public function post(string $chemin, array $champs = []): ResponseInterface
    {
        return $this->client->post($chemin, ['form_params' => $champs, 'headers' => ['X-XSRF-TOKEN' => $this->jetonCsrf()]]);
    }

    /**
     * Se connecte pour de vrai : page de connexion, jeton, formulaire, puis code de la double vérification s'il est demandé.
     */
    public function seConnecter(string $courriel, string $motDePasse = 'password', ?string $code = null): void
    {
        $reponse = $this->post('/login', ['email' => $courriel, 'password' => $motDePasse]);

        if (str_contains($reponse->getHeaderLine('Location'), 'two-factor-challenge')) {
            if ($code === null) {
                throw new RuntimeException('Le compte exige un code et le test n\'en a pas fourni.');
            }

            $reponse = $this->post('/two-factor-challenge', ['code' => $code]);
        }

        if ($reponse->getStatusCode() !== 302 || str_contains($reponse->getHeaderLine('Location'), '/login')) {
            throw new RuntimeException('Connexion refusée : '.$reponse->getStatusCode().' '.$reponse->getHeaderLine('Location'));
        }
    }

    private function jetonCsrf(): string
    {
        $cookie = $this->cookies->getCookieByName('XSRF-TOKEN');

        if (! $cookie instanceof SetCookie) {
            $this->client->get('/login');
            $cookie = $this->cookies->getCookieByName('XSRF-TOKEN');
        }

        return urldecode((string) $cookie?->getValue());
    }
}
