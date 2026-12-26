<?php

namespace App\Support;

use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** De la question d'une famille à la page à corriger, puis retour. Le chemin s'oublie dès que la question est rouverte. */
final class RetourQuestion
{
    private const CLE = 'question_ouverte';

    public static function garder(string $adresse, SchoolEnquiry $question): string
    {
        return AdressesEcole::avec($adresse, [self::CLE => $question->id]);
    }

    /** L'adresse de la question qui a mené ici, d'un écran de correction à l'autre. */
    public static function adresse(Request $request, SchoolMembership $mandat, Campus $site): ?string
    {
        $id = $request->query(self::CLE);
        if (is_string($id) && Str::isUuid($id)) {
            $request->session()->put(self::CLE, $id);
        }
        $id = $request->session()->get(self::CLE);
        $question = $id === null ? null : SchoolEnquiry::query()->where('campus_id', $site->id)->find($id);

        return $question ? AdressesEcole::question($mandat, $question) : null;
    }

    public static function oublier(Request $request): void
    {
        $request->session()->forget(self::CLE);
    }
}
