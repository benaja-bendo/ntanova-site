<?php

namespace App\Http\Middleware;

use App\Support\Acces\Relecture;
use App\Support\Demandes\Place;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autour des gestes qui donnent ou retirent un accès : reçoit la confirmation d'une relecture, et rend ce qui a été écrit quand le geste est refusé.
 * Le contrôleur, lui, demande la relecture et reste seul à décider.
 */
final class RelireAvantDAgir
{
    /** Aucune promesse sur ce qui a été écrit : il revient quand son formulaire existe encore, et l'écran le montre alors. */
    public const CHANGEE = 'Ça a changé entre-temps. Rien n’a été enregistré. Relis, puis recommence si c’est encore utile.';

    public const CHANGEE_POUR_VOUS = 'Ça a changé entre-temps. Rien n’a été enregistré. Relisez, puis recommencez si c’est encore utile.';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('post')) {
            return $next($request);
        }
        $cle = $request->request->get('relecture');
        if ($cle !== null) {
            $lue = Relecture::lire($request, $cle);
            if ($lue === null || $lue['servie'] || $lue['action'] !== $request->url()) {
                return Relecture::perdue($lue, $request->url());
            }
            if ($request->request->has('modifier')) {
                return redirect(self::saisie($lue['retour'], $lue['champs']))->withInput($lue['champs']);
            }
            Relecture::reprendre($request, $lue);
        }
        $champs = Relecture::champs($request);
        $reponse = $next($request);
        if ($cle !== null) {
            Relecture::servir($request, (string) $cle);
        }
        if ($reponse->getStatusCode() === Response::HTTP_CONFLICT) {
            // Ouverte depuis « À traiter » ou un dossier : le retour sait si la demande attend encore, et le dit. Ce qui a été écrit le suit.
            if (Place::portee($request)?->demande !== null) {
                $request->session()->flashInput($champs);

                return $reponse;
            }

            return back()->withInput($champs)->withErrors(['demande' => Relecture::promoteur($request->url()) === null ? self::CHANGEE : self::CHANGEE_POUR_VOUS]);
        }

        if ($reponse instanceof RedirectResponse && in_array('errors', $request->session()->get('_flash.new', []), true)) {
            $reponse->setTargetUrl(self::saisie($reponse->getTargetUrl(), $champs));
        }

        return $reponse;
    }

    /**
     * La page s'ouvre sur le formulaire rouvert, pas tout en haut. Un simple bouton n'a pas de nom de formulaire : rien à rouvrir.
     *
     * @param  array<string, mixed>  $champs
     */
    private static function saisie(string $adresse, array $champs): string
    {
        return isset($champs['formulaire']) ? Str::before($adresse, '#').'#saisie' : $adresse;
    }
}
