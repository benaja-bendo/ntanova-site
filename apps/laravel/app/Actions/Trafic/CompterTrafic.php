<?php

namespace App\Actions\Trafic;

use App\Enums\MesureTrafic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Comptage serveur quotidien agrégé, sans cookie, sans IP et sans donnée personnelle. */
final class CompterTrafic
{
    private const ROBOTS = '/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|twitterbot|linkedinbot|lighthouse|headlesschrome|curl\/|wget\/|python-requests|go-http-client|uptimerobot|pingdom|ahrefs|semrush|mj12|dotbot|petalbot|bytespider|gptbot|claudebot|applebot/i';

    /** @param array{mots: string, autres: bool, trouve: bool}|null $recherche */
    public function enregistrerVisite(Request $request, MesureTrafic $evenement, ?string $campusId = null, ?array $recherche = null): void
    {
        if (! $request->isMethod('GET') || self::estAutomate($request) || self::estPrechargement($request) || ! self::estNavigationDocument($request)) {
            return;
        }
        if ($evenement->exigeSite() && $campusId === null) {
            return;
        }

        $this->incrementer($evenement, $campusId);
        if ($recherche !== null) {
            DB::statement('insert into public_search_daily (day, words, other_words, found, hits, updated_at) values (?, ?, ?, ?, 1, ?) on conflict (day, words, other_words, found) do update set hits = public_search_daily.hits + 1, updated_at = excluded.updated_at',
                [now('Africa/Brazzaville')->toDateString(), $recherche['mots'], $recherche['autres'], $recherche['trouve'], now()]);
        }
    }

    public function enregistrerInteraction(Request $request, string $evenement, string $campusId, ?string $cible): void
    {
        if (self::estAutomate($request)) {
            return;
        }

        DB::transaction(function () use ($evenement, $campusId, $cible): void {
            if ($evenement !== 'rubrique') {
                $this->incrementer(MesureTrafic::from($evenement), $campusId);
            }
            if ($cible !== null) {
                DB::statement(
                    'insert into public_interest_daily (day, campus_id, target, hits) values (?, ?, ?, 1) on conflict (campus_id, day, target) do update set hits = public_interest_daily.hits + 1',
                    [now('Africa/Brazzaville')->toDateString(), $campusId, $cible],
                );
            }
        });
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

    private static function estNavigationDocument(Request $request): bool
    {
        $destination = strtolower((string) $request->headers->get('Sec-Fetch-Dest', ''));
        if ($destination !== '' && $destination !== 'document') {
            return false;
        }
        $mode = strtolower((string) $request->headers->get('Sec-Fetch-Mode', ''));
        if ($mode !== '' && $mode !== 'navigate') {
            return false;
        }

        return true;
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
