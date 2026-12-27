<?php

namespace App\Support\Acces;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Deux temps pour donner ou retirer un accès : lire ce que cela change, puis confirmer. Tant que la page de relecture n'a pas été confirmée, rien n'est écrit.
 *
 * Ce qui a été saisi et ce qui a été montré restent côté serveur, chiffrés, dans la session de la personne. Le navigateur ne renvoie qu'une clé :
 * il ne peut ni changer un champ après la relecture, ni confirmer une phrase qu'il n'a pas reçue.
 */
final class Relecture
{
    private const SESSION = 'relectures';

    /** Attributs de la requête : la relecture que l'on confirme, et celle que l'on vient de demander. */
    private const LUE = 'relecture.lue';

    public const DEMANDEE = 'relecture.demandee';

    private const GARDEES = 5;

    private const A_PART = ['_token', '_method', 'relecture', 'modifier'];

    /**
     * Rien si la personne vient de confirmer exactement cette conséquence ; sinon, la page où la relire.
     *
     * @param  Closure(): mixed  $essai  le geste lui-même : joué puis défait, pour que ses refus arrivent avant la relecture
     * @param  Closure(): Consequence  $consequence
     * @param  Closure(string): string|null  $page  l'adresse où la relire, quand ce n'est pas l'administration qui agit
     */
    public static function demander(Request $request, Closure $essai, Closure $consequence, ?Closure $page = null): ?RedirectResponse
    {
        $lue = $request->attributes->get(self::LUE);
        if ($lue === null) {
            self::essayer($essai);
        }
        $prevue = $consequence()->valeurs();
        if ($lue !== null && $lue['consequence'] === $prevue) {
            return null;
        }
        if ($lue !== null) {
            self::essayer($essai);
        }
        $cle = Str::random(24);
        $toutes = $request->session()->get(self::SESSION, []);
        $toutes[$cle] = encrypt([
            'compte' => $request->user()->getKey(), 'action' => $request->url(), 'adresse' => $request->fullUrl(), 'retour' => self::retour($request),
            'champs' => self::champs($request), 'consequence' => $prevue, 'changee' => $lue !== null, 'servie' => false,
        ]);
        $request->session()->put(self::SESSION, array_slice($toutes, -self::GARDEES, preserve_keys: true));
        $request->attributes->set(self::DEMANDEE, true);

        return redirect($page ? $page($cle) : route('admin.relire', $cle));
    }

    /** @return array{compte: string, action: string, adresse: string, retour: string, champs: array<string, mixed>, consequence: array<string, mixed>, changee: bool, servie: bool}|null */
    public static function lire(Request $request, mixed $cle): ?array
    {
        $gardee = is_string($cle) ? ($request->session()->get(self::SESSION, [])[$cle] ?? null) : null;
        $lue = is_string($gardee) ? decrypt($gardee) : null;

        return $lue !== null && $lue['compte'] === $request->user()?->getKey() ? $lue : null;
    }

    /**
     * La confirmation reprend la saisie gardée, et la page d'où elle vient : un refus y ramène, avec ce qui a été écrit.
     *
     * @param  array{retour: string, champs: array<string, mixed>, consequence: array<string, mixed>}  $lue
     */
    public static function reprendre(Request $request, array $lue): void
    {
        $request->request->replace($lue['champs']);
        $request->headers->set('referer', $lue['retour']);
        $request->attributes->set(self::LUE, $lue);
    }

    /** Une relecture ne sert qu'une fois. */
    public static function servir(Request $request, string $cle): void
    {
        $lue = self::lire($request, $cle);
        if ($lue !== null) {
            $request->session()->put(self::SESSION.'.'.$cle, encrypt(['servie' => true, 'champs' => []] + $lue));
        }
    }

    /**
     * Une page de confirmation déjà servie, ou expirée : le refus nomme ce dont il s'agit, et y ramène.
     *
     * @param  array{retour: string, action: string, consequence: array<string, mixed>}|null  $lue
     * @param  string|null  $adresse  l'adresse appelée, quand la session n'a plus rien
     */
    public static function perdue(?array $lue, ?string $adresse = null): RedirectResponse
    {
        $action = $lue['action'] ?? $adresse;
        $promoteur = $action === null ? null : self::promoteur($action);
        $message = $action !== null && self::vientDesMessages($action);
        $dossier = $action === null ? null : self::dossier($action);
        $quoi = match (true) {
            $promoteur !== null => 'Regardez où en est cette direction avant de recommencer.',
            $message => 'Regarde où en est ce message avant de recommencer.',
            $dossier !== null => 'Regarde où en est cette école avant de recommencer.',
            $action !== null => 'Regarde où en est cet accès avant de recommencer.',
            default => 'Regarde ce qui a changé avant de recommencer.',
        };

        return redirect($lue['retour'] ?? match (true) {
            $promoteur !== null => $promoteur,
            // L'adresse qui agit sur un message est aussi celle qui le montre.
            $message => $action,
            $dossier !== null => $dossier,
            $action !== null => route('admin.groupe', 'acces'),
            default => route('admin'),
        })->withErrors(['relecture' => ($lue === null ? '' : '« '.$lue['consequence']['titre'].' » : ').($lue === null ? 'Cette' : 'cette').' page de confirmation a déjà servi, ou a expiré. '.$quoi]);
    }

    public static function vientDesMessages(string $adresse): bool
    {
        return str_starts_with($adresse, route('admin.messages.index').'/');
    }

    /** Le dossier de l'école où ce geste se fait, s'il se fait depuis un dossier. */
    public static function dossier(string $adresse): ?string
    {
        $debut = route('admin.catalogue.index').'/sites/';
        $site = str_starts_with($adresse, $debut) ? Str::before(Str::after($adresse, $debut), '/') : '';

        return Str::isUuid($site) ? route('admin.catalogue.site', $site) : null;
    }

    /** La page du promoteur dont ce geste vient : on l'y ramène, et on le vouvoie. */
    public static function promoteur(string $adresse): ?string
    {
        $titre = preg_match('~/mon-ecole/promoteur/([0-9a-f-]{36})(?:/|$)~', $adresse, $lu) === 1 ? $lu[1] : null;

        return $titre !== null && Str::isUuid($titre) ? route('promoteur.voir', $titre) : null;
    }

    /** @return array<string, mixed> */
    public static function champs(Request $request): array
    {
        return array_diff_key($request->request->all(), array_flip(self::A_PART));
    }

    private static function retour(Request $request): string
    {
        $page = url()->previous();

        return str_starts_with($page, $request->getSchemeAndHttpHost().'/') && ! str_contains($page, '/relire/') ? $page
            : (self::vientDesMessages($request->url()) ? $request->url() : self::promoteur($request->url()) ?? self::dossier($request->url()) ?? route('admin.groupe', 'acces'));
    }

    /** Joue le geste, puis le défait toujours : seuls ses refus comptent. */
    private static function essayer(Closure $geste): void
    {
        DB::beginTransaction();
        try {
            $geste();
        } finally {
            DB::rollBack();
        }
    }
}
