<?php

namespace App\Actions\Messages;

use Illuminate\Support\Facades\DB;

final class Plafonds
{
    public const CREATIONS = 300;

    public const ECRITURES = 1000;

    public static function jour(): string
    {
        return 'jour:'.now('Africa/Brazzaville')->toDateString();
    }

    /**
     * Appelé dans la transaction du dépôt, après détection d'une répétition identique.
     * Une même section critique protège les deux compteurs, y compris à la première écriture.
     * Aucun refus ne consomme de place et l'IP ne sort pas de la mémoire de cette requête.
     */
    public function reserver(string $connexion, bool $creation): bool
    {
        $heure = now('Africa/Brazzaville');
        $jour = self::jour();
        $empreinte = hash_hmac('sha256', $heure->format('Y-m-d H').'|'.$connexion, config('app.key'));
        $seuils = [
            $empreinte => [20, 60, $heure->copy()->addHour()->startOfHour()],
            $jour => [self::CREATIONS, self::ECRITURES, $heure->copy()->addDay()->startOfDay()],
        ];

        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['demandes:'.$jour]);
        $actuels = DB::table('public_request_quotas')->whereIn('bucket', array_keys($seuils))->get()->keyBy('bucket');
        $nouveaux = [];
        foreach ($seuils as $cle => [$maxCreations, $maxEcritures, $fin]) {
            $creations = ($actuels[$cle]->creations ?? 0) + (int) $creation;
            $ecritures = ($actuels[$cle]->writes ?? 0) + 1;
            if ($ecritures > $maxEcritures || $creations > $maxCreations) {
                return false;
            }
            $nouveaux[] = [
                'bucket' => $cle, 'creations' => $creations, 'writes' => $ecritures,
                'expires_at' => $fin->utc(), 'limit_at' => $actuels[$cle]->limit_at ??
                    ($ecritures === $maxEcritures || $creations === $maxCreations ? now() : null),
            ];
        }
        DB::table('public_request_quotas')->upsert($nouveaux, 'bucket');

        return true;
    }
}
