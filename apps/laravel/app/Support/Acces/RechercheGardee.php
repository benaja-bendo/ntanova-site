<?php

namespace App\Support\Acces;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Le nom ou l'adresse que l'on cherche reste dans la session, chiffré. L'adresse de la page, qui se copie et se journalise, n'en porte qu'une clé. */
final class RechercheGardee
{
    private const GARDEES = 10;

    public function __construct(private readonly string $page) {}

    public function garder(Request $request, ?string $texte): ?string
    {
        $texte = Str::squish((string) $texte);
        if ($texte === '') {
            return null;
        }
        $cle = Str::random(12);
        $request->session()->put($this->session(), array_slice([...$this->toutes($request), 'r'.$cle => encrypt($texte)], -self::GARDEES, preserve_keys: true));

        return $cle;
    }

    /** Vide pour une clé inconnue : la session a expiré, ou l'adresse vient d'un autre appareil. */
    public function lire(Request $request, mixed $cle): string
    {
        $gardee = is_string($cle) ? ($this->toutes($request)['r'.$cle] ?? null) : null;

        return is_string($gardee) ? decrypt($gardee) : '';
    }

    /** @return array<string, string> */
    private function toutes(Request $request): array
    {
        return $request->session()->get($this->session(), []);
    }

    private function session(): string
    {
        return 'recherches.'.$this->page;
    }
}
