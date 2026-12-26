<?php

namespace App\Http\Middleware;

use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Pilotage\LignesATraiter;
use App\Support\Demandes\Place;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Une décision prise depuis « À traiter », ou depuis le dossier d'une école, y revient, au même filtre et au même endroit. L'adresse de retour se construit ici,
 * avec des valeurs contrôlées : rien de ce que le navigateur envoie n'est suivi tel quel. Les autres pages gardent leur retour.
 *
 * Deux façons de décider : sur place, à côté de la liste ou dans le dossier (« retour »), ou sur l'écran de la demande, ouvert depuis l'un des deux (« place »).
 */
final class RetourATraiter
{
    public const RETOUR = 'a-traiter';

    /** Le temps, en secondes, de voir le nouveau bouton. Chaque appui trop tôt le relance : appuyer sans relire ne finit jamais par décider. */
    private const PAUSE = 3;

    /** Les gestes qui mettent en ligne : protégés aussi sur un écran ouvert par le menu. */
    private const PUBLIER = ['admin.rubriques.publier', 'admin.formations.publier', 'admin.publication.publier'];

    private const MEMOIRE = 'a_traiter.derniere_decision';

    private const REMPLACANTE = 'a_traiter.remplacante';

    private const CHANGEE = 'Cette demande a changé entre-temps. Rien d’autre n’a été enregistré.';

    private const PAGE_CHANGEE = 'Cette page a changé entre-temps. Rien n’a été enregistré. Relis-la, puis recommence.';

    public function __construct(private readonly DemandesATraiter $demandes) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $surPlace = $request->query('retour') === self::RETOUR;
        $ecran = $surPlace ? null : Place::portee($request);
        if (! $request->isMethod('post')) {
            return $next($request);
        }
        if (! $surPlace && $ecran === null) {
            return $this->parLeMenu($request, $next);
        }
        $place = $ecran ?? Place::lire($request->query());
        $masques = $request->routeIs('admin.rubriques.masques');
        $derniere = $request->session()->get(self::MEMOIRE);
        // Le bouton suivant arrive à la place du premier : un second appui ne doit ni publier, ni décider de la demande d'après.
        if (! $masques && self::tropTot($derniere)) {
            return $this->relire($request, $derniere, $this->rouvrir($request, $place), $place->demande === null);
        }

        // Le nom se lit avant : une fois décidée, la demande n'est plus dans la liste. Un dossier ne parle que d'une école.
        $nom = $masques || $place->demande === null || $place->dossier !== null || ! $request->user() ? null
            : $this->demandes->trouver($request->user(), $request->user()->gestesInternes(), $place->demande)?->nom;
        $reponse = $next($request);
        if ($ecran !== null) {
            return $this->depuisEcran($request, $reponse, $ecran, $nom);
        }
        if ($reponse->getStatusCode() === Response::HTTP_CONFLICT) {
            return $this->rouvrir($request, $place)->withErrors(['demande' => $place->demande === null ? self::PAGE_CHANGEE : self::CHANGEE]);
        }
        if (! $reponse instanceof RedirectResponse || ! $request->user()) {
            return $reponse;
        }
        if ($this->enErreur($request)) {
            $saisie = array_filter($request->post(), is_string(...));
            $request->session()->flashInput(['demande' => $this->identifiant($request)] + array_diff_key($saisie, ['_token' => 1]));

            return $reponse->setTargetUrl($place->ouverte());
        }
        if ($masques) {
            return $reponse->setTargetUrl($place->ouverte());
        }
        // Accepter n'est qu'une moitié du travail : la demande reste ouverte pour qui peut aussi la publier.
        $reste = str_contains($reponse->getTargetUrl(), '#publier-') || ($request->post('geste') === 'verifier' && $request->user()->peutEnInterne('publier'));
        $this->retenir($request, $reste ? null : $nom);

        return $reponse->setTargetUrl($reste ? $place->ouverte() : $place->reprise());
    }

    /** Le bouton qui publie vient-il de remplacer celui d'une décision ? En millisecondes, le temps à attendre ; rien sinon. */
    public static function attente(Request $request): ?int
    {
        $derniere = $request->hasSession() ? $request->session()->get(self::MEMOIRE) : null;

        return is_array($derniere) && (! isset($derniere['affichee']) || self::tropTot($derniere)) ? self::PAUSE * 1000 : null;
    }

    private static function tropTot(mixed $derniere): bool
    {
        return is_array($derniere) && now()->getPreciseTimestamp(3) - $derniere['instant'] < self::PAUSE * 1000;
    }

    /**
     * Un écran ouvert par le menu garde son propre retour. Seul un geste qui publie y attend : son bouton n'existe que sur une page servie après la décision.
     *
     * @param  Closure(Request): Response  $next
     */
    private function parLeMenu(Request $request, Closure $next): Response
    {
        $publie = $request->routeIs(self::PUBLIER) || ($request->routeIs('admin.accords.traiter') && $request->post('geste') === 'publier');
        $derniere = $request->session()->get(self::MEMOIRE);
        if ($publie && isset($derniere['affichee']) && self::tropTot($derniere)) {
            return $this->relire($request, $derniere, redirect(url()->previous(route('admin')).'#publier-'.($request->route('proposition') ?? $request->route('id'))), false);
        }
        $reponse = $next($request);
        if ($reponse instanceof RedirectResponse && ! $this->enErreur($request) && ($publie || str_contains($reponse->getTargetUrl(), '#publier-'))) {
            $this->retenir($request, null);
        }

        return $reponse;
    }

    /** @param array{instant: float|int, message: ?string} $derniere */
    private function relire(Request $request, array $derniere, RedirectResponse $retour, bool $page): RedirectResponse
    {
        $request->session()->put(self::MEMOIRE, ['instant' => now()->getPreciseTimestamp(3), 'message' => $derniere['message']]);

        return $retour->with('status', $derniere['message'])
            ->withErrors(['demande' => 'Deux appuis trop rapprochés. Seul ton premier appui a compté. '.($page ? 'Relis cette page' : 'Relis cette demande').', puis attends que le bouton prenne sa couleur pour appuyer.']);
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
     * @param  array{filtre?: ?string, page?: ?int, demande?: string, suite?: ?string, dossier?: string, venue?: string}  $place
     */
    public static function suffixe(array $place): string
    {
        return '?'.http_build_query(array_filter(['retour' => self::RETOUR] + $place));
    }

    /** Une nouvelle version vient de remplacer la demande ouverte : la place la suit. */
    public static function remplacer(Request $request, string $cle): void
    {
        $request->attributes->set(self::REMPLACANTE, $cle);
    }

    /** Une demande vient de naître sur un écran ouvert depuis un dossier : c'est elle qu'on y retrouve. Une place qui a déjà sa demande la garde. */
    public static function naitre(Request $request, string $cle): void
    {
        if (Place::portee($request)?->demande === null) {
            self::remplacer($request, $cle);
        }
    }

    /** Une seule règle : une demande qui n'attend plus rend la liste ; sinon son écran reste ouvert, avec la place. */
    private function depuisEcran(Request $request, Response $reponse, Place $place, ?string $nom): Response
    {
        $agent = $request->user();
        $perdue = in_array($reponse->getStatusCode(), [Response::HTTP_CONFLICT, Response::HTTP_NOT_FOUND], true);
        if (! $agent || (! $perdue && ! $reponse instanceof RedirectResponse)) {
            return $reponse;
        }
        $cle = $request->attributes->get(self::REMPLACANTE, $place->demande);
        if ($cle === null) {
            // Ouvert depuis un dossier, sans demande : rien n'est encore né, l'écran garde le chemin du retour.
            return $perdue ? $reponse : $reponse->setTargetUrl($place->sur($reponse->getTargetUrl()));
        }
        // Une première publication se relit en entier sur son écran ; le reste se décide dans le dossier.
        $nee = $place->demande === null && ! str_starts_with($cle, 'premiere.');
        $place = $place->pour($cle);
        $ligne = $this->demandes->trouver($agent, $agent->gestesInternes(), $cle);
        if ($perdue) {
            return match (true) {
                $ligne === null => redirect($place->reprise())->withErrors(['demande' => self::CHANGEE]),
                $reponse->getStatusCode() === Response::HTTP_CONFLICT && $ligne->adresse !== null => redirect($place->sur($ligne->adresse))->withErrors(['demande' => self::CHANGEE]),
                default => $reponse,
            };
        }
        if ($ligne === null) {
            if (! $this->enErreur($request)) {
                $this->retenir($request, $nom);
            }

            return $reponse->setTargetUrl($place->reprise());
        }
        if ($nee) {
            // Préparée depuis le dossier : elle s'y relit et s'y décide.
            $this->retenir($request, null);

            return $reponse->setTargetUrl($place->ouverte());
        }
        $cible = $reponse->getTargetUrl();
        // Le geste renvoie à la liste de cet écran : la demande attend encore, c'est elle qu'on rouvre.
        $dehors = $ligne->adresse !== null && ! str_contains($cible, '#') && Str::startsWith(strtok($ligne->adresse, '?#').'', strtok($cible, '?').'/');

        return $reponse->setTargetUrl($place->sur($dehors ? (string) $ligne->adresse : $cible));
    }

    /** Un geste sur la page entière garde ce qui a été écrit ; une demande se relit d'abord telle qu'elle est. */
    private function rouvrir(Request $request, Place $place): RedirectResponse
    {
        $retour = redirect($place->ouverte());

        return $place->demande === null ? $retour->withInput(array_filter($request->except('_token'), is_string(...))) : $retour;
    }

    /** Une erreur posée par ce geste, pas celle d'une page précédente. */
    private function enErreur(Request $request): bool
    {
        return in_array('errors', $request->session()->get('_flash.new', []), true);
    }

    /** Quand la suivante s'ouvre, la phrase de réussite dit de quelle demande elle parle. */
    private function retenir(Request $request, ?string $nom): void
    {
        $message = $request->session()->get('status');
        if ($message !== null && $nom !== null && ! in_array($nom, LignesATraiter::SANS_NOM, true)) {
            $request->session()->flash('status', $message.' C’était pour : '.$nom.'.');
        }
        $request->session()->put(self::MEMOIRE, ['instant' => now()->getPreciseTimestamp(3), 'message' => $request->session()->get('status')]);
    }

    private function identifiant(Request $request): ?string
    {
        $demande = $request->query('demande');

        return is_string($demande) ? explode('.', $demande, 2)[1] ?? null : null;
    }
}
