<?php

namespace App\Support;

use App\Exceptions\PageIllisible;
use App\Models\Campus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Le site public relu comme par un visiteur sans compte. Son adresse vient de la configuration, et de nulle part ailleurs.
 */
final class SitePublic
{
    private const POIDS_MAX = 3 * 1024 * 1024;

    /** L'adresse du site, ou rien si elle n'est pas sûre : https hors d'un ordinateur de développeur. */
    public function origine(): ?string
    {
        $adresse = rtrim((string) config('app.url'), '/');
        $admise = app()->environment(['local', 'testing'])
            ? preg_match('#^https?://(127\.0\.0\.1|localhost|[a-z0-9-]+\.localhost|[a-z0-9-]+\.test)(:[0-9]{1,5})?$#iD', $adresse) === 1
            : self::enLigne($adresse);

        return $admise ? $adresse : null;
    }

    /** Une adresse https qu'un visiteur peut ouvrir, jamais celle d'un ordinateur de développeur. */
    public static function enLigne(string $adresse): bool
    {
        return preg_match('#^https://(?!.*\.(?:localhost|local|test|internal|invalid)$)(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$#iD', $adresse) === 1;
    }

    public function fiche(Campus $site, string $parametres = ''): string
    {
        $reponse = $this->lire(route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/'.$parametres);
        if ($reponse->status() !== 200 || blank($reponse->body())) {
            throw new PageIllisible('La page a répondu '.$reponse->status().' ou rien.');
        }

        return $reponse->body();
    }

    /** Aucune redirection suivie, aucun cookie, un délai et un poids bornés. */
    public function lire(string $chemin): Response
    {
        $origine = $this->origine() ?? throw new PageIllisible('L’adresse du site public n’est pas valable dans la configuration.');
        try {
            $reponse = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)
                // « bot » : la mesure des visites ne compte pas ces lectures.
                ->withHeaders(['Cache-Control' => 'no-cache', 'User-Agent' => 'NTanova-controle (bot)'])
                ->withOptions(['decode_content' => false, 'progress' => fn (mixed $total, mixed $recu) => $this->peser(max((int) $total, (int) $recu))])
                ->get($origine.$chemin);
        } catch (ConnectionException $erreur) {
            // Notre propre arrêt pendant la lecture revient enveloppé dans une erreur de connexion.
            for ($cause = $erreur->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof PageIllisible) {
                    throw $cause;
                }
            }
            throw new PageIllisible('Page injoignable : '.$erreur->getMessage(), previous: $erreur);
        }
        $this->peser(strlen($reponse->body()));

        return $reponse;
    }

    private function peser(int $octets): void
    {
        if ($octets > self::POIDS_MAX) {
            throw new PageIllisible('Page trop lourde : lecture arrêtée.');
        }
    }
}
