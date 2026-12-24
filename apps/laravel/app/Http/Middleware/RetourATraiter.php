<?php

namespace App\Http\Middleware;

use App\Actions\Pilotage\DemandesATraiter;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Une décision prise depuis « À traiter » y revient, au même filtre et au même endroit. L'adresse de retour se construit ici,
 * avec des valeurs contrôlées : rien de ce que le navigateur envoie n'est suivi tel quel. Les autres pages gardent leur retour.
 */
final class RetourATraiter
{
    public const RETOUR = 'a-traiter';

    /** Le temps, en secondes, de voir le nouveau bouton : un double appui arrive avant. */
    private const PAUSE = 1.5;

    private const MEMOIRE = 'a_traiter.derniere_decision';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('post') || $request->query('retour') !== self::RETOUR) {
            return $next($request);
        }
        $masques = $request->routeIs('admin.rubriques.masques');
        $derniere = $request->session()->get(self::MEMOIRE);
        // Le bouton suivant arrive à la place du premier : un second appui ne doit ni publier, ni décider de la demande d'après.
        if (! $masques && is_array($derniere) && now()->getPreciseTimestamp(3) - $derniere['instant'] < self::PAUSE * 1000) {
            return redirect($this->adresse($request, true))->with('status', $derniere['message'])
                ->withErrors(['demande' => 'Deux appuis trop rapprochés. Seul ton premier appui a compté. Relis cette demande, puis appuie de nouveau.']);
        }

        $reponse = $next($request);
        if ($reponse->getStatusCode() === Response::HTTP_CONFLICT) {
            return redirect($this->adresse($request, true))->withErrors(['demande' => 'Cette demande a changé entre-temps. Rien d’autre n’a été enregistré.']);
        }
        if (! $reponse instanceof RedirectResponse || ! $request->user()) {
            return $reponse;
        }
        // Une erreur posée par ce geste, pas celle d'une page précédente.
        if (in_array('errors', $request->session()->get('_flash.new', []), true)) {
            $saisie = array_filter($request->post(), is_string(...));
            $request->session()->flashInput(['demande' => $this->identifiant($request)] + array_diff_key($saisie, ['_token' => 1]));

            return $reponse->setTargetUrl($this->adresse($request, true));
        }
        if ($masques) {
            return $reponse->setTargetUrl($this->adresse($request, true));
        }
        $request->session()->put(self::MEMOIRE, ['instant' => now()->getPreciseTimestamp(3), 'message' => $request->session()->get('status')]);

        // Accepter n'est qu'une moitié du travail : la demande reste ouverte pour qui peut aussi la publier.
        return $reponse->setTargetUrl($this->adresse($request, str_contains($reponse->getTargetUrl(), '#publier-')
            || ($request->post('geste') === 'verifier' && $request->user()->peutEnInterne('publier'))));
    }

    /** La page qui suit une décision vient d'être servie : le délai part d'elle, une seule fois, car un réseau lent la livre tard. */
    public static function affichee(Request $request): void
    {
        $derniere = $request->session()->get(self::MEMOIRE);
        if (is_array($derniere) && ! isset($derniere['affichee'])) {
            $request->session()->put(self::MEMOIRE, ['instant' => now()->getPreciseTimestamp(3), 'affichee' => true] + $derniere);
        }
    }

    /**
     * Ce qu'une adresse de décision emporte pour revenir au bon endroit.
     *
     * @param  array{filtre?: ?string, page?: int, demande: string, suite?: ?string}  $place
     */
    public static function suffixe(array $place): string
    {
        return '?'.http_build_query(array_filter(['retour' => self::RETOUR] + $place));
    }

    private function adresse(Request $request, bool $garder): string
    {
        $cle = fn (string $nom): ?string => is_string($valeur = $request->query($nom)) && preg_match(DemandesATraiter::CLE, $valeur) ? $valeur : null;
        $filtre = $request->query('filtre');
        $suite = $cle('suite');

        return route('admin', array_filter([
            'filtre' => is_string($filtre) && isset(DemandesATraiter::FILTRES[$filtre]) ? $filtre : null,
            'page' => max(0, (int) filter_var($request->query('page'), FILTER_VALIDATE_INT)) ?: null,
            'demande' => $garder ? $cle('demande') : null,
            'suite' => $suite,
        ])).($suite !== null && ! $garder ? '#ligne-'.$suite : '');
    }

    private function identifiant(Request $request): ?string
    {
        $demande = $request->query('demande');

        return is_string($demande) ? explode('.', $demande, 2)[1] ?? null : null;
    }
}
