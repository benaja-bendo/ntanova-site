<?php

namespace App\Support\Navigation;

use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Http\Request;

/** Le cadre des pages connectées : un seul espace à la fois, et le menu de cet espace. */
final readonly class Cadre
{
    /** @param array<string, list<Entree>> $groupes Le titre de chaque groupe, puis ses entrées. */
    private function __construct(public string $espace, public string $nom, public array $groupes) {}

    /** Rien pour un visiteur, une adresse non confirmée ou une page de connexion : elles gardent l'en-tête du site. */
    public static function pour(Request $request, ?SchoolMembership $mandat = null, bool $public = false): ?self
    {
        $compte = $request->user();
        if ($public || ! $compte instanceof User || ! $compte->hasVerifiedEmail() || $compte->closed_at !== null) {
            return null;
        }
        if ($mandat !== null) {
            return new self('ecole', 'Mon école', [$mandat->institution->name => MenuEcole::entrees($request, $compte, $mandat)]);
        }
        if ($request->routeIs('admin', 'admin.*', 'aide.assistance.*', 'aide.acces.*')) {
            return new self('admin', 'Administration', MenuAdministration::groupes($request, $compte));
        }

        if (MenuCompte::enseigne($request)) {
            return new self('cours', 'Mes cours', ['Mes cours' => MenuCompte::cours($request)]);
        }

        return MenuCompte::concerne($request)
            ? new self('compte', 'Mon compte', ['Mon compte' => MenuCompte::entrees($request)])
            : null;
    }

    /** L'adresse exacte est « page » ; une page rangée dessous est « true ». */
    public static function courant(Request $request, string $url, bool $dedans): ?string
    {
        if (! $dedans) {
            return null;
        }

        return rtrim($request->url(), '/') === rtrim(strtok($url, '?') ?: $url, '/') ? 'page' : 'true';
    }

    /** Sur l'adresse de l'école ou des relais, la sortie ferme les trois espaces du navigateur. */
    public static function deconnexion(Request $request): string
    {
        $hotes = config('espaces.hotes');

        return match (true) {
            ! is_array($hotes) || $hotes === [] => route('logout'),
            $request->getHost() === ($hotes['ecole'] ?? null) => route('ecole.deconnexion'),
            $request->getHost() === ($hotes['relais'] ?? null) => route('relais.deconnexion'),
            default => route('logout'),
        };
    }
}
