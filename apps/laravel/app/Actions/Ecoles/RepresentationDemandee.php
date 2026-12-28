<?php

namespace App\Actions\Ecoles;

use App\Models\Campus;
use App\Support\AdresseVisee;
use Illuminate\Http\Request;

/** « Je représente cette école », choisi avant la connexion : la page d’accès rappelle de quel site il s’agit. */
final class RepresentationDemandee
{
    /** @return ?array{ecole:string} */
    public function handle(Request $request): ?array
    {
        $numero = AdresseVisee::lire($request, 'representation.index')['choix']['numero'] ?? null;
        if (! is_string($numero) || ! preg_match('/^[1-9]\d{5}$/', $numero)) {
            return null;
        }
        $site = Campus::query()->publiques()->with('institution:id,name')->where('public_number', $numero)->first();

        return $site ? ['ecole' => implode(' · ', array_unique(array_filter([$site->institution->name, $site->label, $site->city])))] : null;
    }
}
