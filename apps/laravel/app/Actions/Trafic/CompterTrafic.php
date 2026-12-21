<?php

namespace App\Actions\Trafic;

use App\Enums\MesureTrafic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Comptage serveur quotidien agrégé, sans cookie, sans IP et sans donnée personnelle. */
final class CompterTrafic
{
    private const ROBOTS = '/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|twitterbot|linkedinbot|lighthouse|headlesschrome|curl\/|wget\/|python-requests|go-http-client|uptimerobot|pingdom|ahrefs|semrush|mj12|dotbot|petalbot|bytespider|gptbot|claudebot|applebot/i';

    public function enregistrerVisite(Request $request, MesureTrafic $evenement, ?string $campusId = null): void
    {
        if (! $request->isMethod('GET') || self::estAutomate($request) || self::estPrechargement($request)) {
            return;
        }
        if ($evenement->exigeSite() && $campusId === null) {
            return;
        }

        $this->incrementer($evenement, $campusId);
    }

    public function enregistrerInteraction(Request $request, MesureTrafic $evenement, string $campusId): void
    {
        if (! in_array($evenement, [MesureTrafic::PartageFiche, MesureTrafic::ClicContact], true)) {
            return;
        }
        if (self::estAutomate($request)) {
            return;
        }

        $this->incrementer($evenement, $campusId);
    }

    public static function estAutomate(Request $request): bool
    {
        $agent = (string) $request->userAgent();

        return $agent !== '' && preg_match(self::ROBOTS, $agent) === 1;
    }

    private static function estPrechargement(Request $request): bool
    {
        foreach (['Sec-Purpose', 'Purpose', 'X-Purpose'] as $entete) {
            $valeur = strtolower((string) $request->headers->get($entete, ''));
            if ($valeur !== '' && (str_contains($valeur, 'prefetch') || str_contains($valeur, 'preview'))) {
                return true;
            }
        }

        return false;
    }

    private function incrementer(MesureTrafic $evenement, ?string $campusId): void
    {
        $jour = now('Africa/Brazzaville')->toDateString();
        $cle = $campusId ?? '';

        DB::statement(
            'insert into public_traffic_daily (day, event_type, campus_id, scope_key, hits, updated_at) values (?, ?, ?, ?, 1, ?) on conflict (day, event_type, scope_key) do update set hits = public_traffic_daily.hits + 1, updated_at = excluded.updated_at',
            [$jour, $evenement->value, $campusId, $cle, now()],
        );
    }
}
