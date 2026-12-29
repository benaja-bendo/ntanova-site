<?php

namespace App\Http\Controllers;

use App\Actions\Pages\NiveauDePage;
use App\Actions\Recherche\ChercherSites;
use App\Actions\Recherche\CorrigerRecherche;
use App\Actions\Recherche\Criteres;
use App\Actions\Recherche\ResultatPublic;
use App\Models\Campus;
use App\Models\CampusProgram;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class CarteController extends Controller
{
    public const TUILES = 'annuaire/congo.pmtiles';

    /** Au-delà, la carte envoie seulement le compteur exact et un aperçu borné pour rester légère en 3G. */
    public const MAX_HORS_CARTE = 40;

    public static function urlTuiles(): ?string
    {
        $externe = config('espaces.tuiles_url');
        if (is_string($externe) && $externe !== '' && filter_var($externe, FILTER_VALIDATE_URL) && str_starts_with($externe, 'https://')) {
            return $externe;
        }

        return Storage::disk('local')->exists(self::TUILES) ? '/carte/congo.pmtiles' : null;
    }

    /** Ce que la page doit pouvoir lire : elle-même, et le fichier de la carte s'il est servi ailleurs. */
    public static function connexions(): string
    {
        $parties = parse_url((string) self::urlTuiles());

        return "'self'".(isset($parties['scheme'], $parties['host']) && $parties['scheme'] === 'https'
            ? ' https://'.$parties['host'].(isset($parties['port']) ? ':'.$parties['port'] : '') : '');
    }

    public function ecoles(Request $request, ChercherSites $recherche, CorrigerRecherche $correction, NiveauDePage $calcul): JsonResponse
    {
        $criteres = $correction->retenir(Criteres::depuis($request));
        $base = $recherche->requete($criteres);
        $situes = (clone $base)->whereNotNull('campuses.latitude')->whereNotNull('campuses.longitude')->avecLogo()->get();
        $sansPoint = (clone $base)->where(fn ($q) => $q->whereNull('campuses.latitude')->orWhereNull('campuses.longitude'));
        $horsCarteTotal = (clone $sansPoint)->count();
        $autres = $horsCarteTotal > 0 ? $sansPoint->avecLogo()->limit(self::MAX_HORS_CARTE)->get() : collect();

        $niveaux = $calcul->pour($situes->concat($autres));
        $features = $situes->values()->map(fn (Campus $site, int $index) => ResultatPublic::point($site, $criteres, $index, $niveaux[$site->id]->niveau));
        $horsCarte = $autres->values()->map(fn (Campus $site, int $index) => ResultatPublic::point($site, $criteres, $situes->count() + $index, $niveaux[$site->id]->niveau)['properties']);

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $features,
            'total' => $situes->count() + $horsCarteTotal,
            'horsCarte' => $horsCarte,
            'horsCarteTotal' => $horsCarteTotal,
        ], 200, ['X-Robots-Tag' => 'noindex']);
    }

    public function index(Request $request, ChercherSites $recherche, CorrigerRecherche $correction): JsonResponse
    {
        $sites = $recherche->requete($correction->retenir(Criteres::depuis($request)))->with(['programs' => fn ($q) => $q->actifs()])->limit(500)->get();

        return response()->json($sites->toBase()->map(fn (Campus $site): array => [
            'i' => $site->public_number, 'n' => $site->institution->name, 'e' => $site->label, 'u' => $site->adressePublique().'/',
            'd' => implode(' › ', array_filter(['Congo', $site->city, $site->district])),
            'z' => implode('/', array_map(fn ($nom) => Str::slug($nom), array_filter(['congo', $site->city, $site->district]))),
            'q' => $site->neighbourhood, 'r' => $site->landmark, 'c' => $site->cycles->pluck('cycle'),
            'f' => $site->programs->map(fn (CampusProgram $programme) => ['c' => $programme->cycle, 't' => $programme->title,
                's' => $programme->track, 'd' => $programme->diploma, 'm' => $programme->domain, 'y' => $programme->schedules]),
            'la' => $site->latitude, 'lo' => $site->longitude, 'o' => (int) (bool) $site->surveyed_at, 'k' => $site->getAttribute('statut'),
            't' => $site->surveyed_at?->toDateString(),
        ]), 200, ['X-Robots-Tag' => 'noindex']);
    }

    public function fond(Request $request, string $fichier): BinaryFileResponse
    {
        $chemin = match ($fichier) {
            'congo.pmtiles' => Storage::disk('local')->path(self::TUILES),
            'style.json','zones.geojson' => public_path('build/'.$fichier),
            default => abort(404),
        };
        abort_unless(is_file($chemin), 404);

        $reponse = response()->file($chemin, [
            'Content-Type' => $fichier === 'congo.pmtiles' ? 'application/octet-stream' : 'application/json',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => $fichier === 'congo.pmtiles' ? 'public, max-age=86400' : 'public, max-age=3600',
            'X-Robots-Tag' => 'noindex',
        ]);
        $taille = filesize($chemin);
        $modifie = filemtime($chemin);
        if ($taille !== false && $modifie !== false) {
            $reponse->setEtag(sprintf('%x-%x', $taille, $modifie));
            $reponse->isNotModified($request);
        }

        return $reponse;
    }
}
