<?php

namespace App\Http\Controllers\Relais;

use App\Actions\Ecoles\RecevoirSignalement;
use App\Actions\Identite\ConnexionNavigateur;
use App\Actions\Relais\EcolesPresDuRelais;
use App\Actions\Relais\EnregistrerPieces;
use App\Actions\Relais\SuiviReleves;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\SchoolReport;
use App\Models\SchoolReportPhoto;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class CollecteController extends Controller
{
    public function session(Request $request): JsonResponse
    {
        return response()->json($this->etat($request));
    }

    public function quitter(Request $request): Response
    {
        $ref = $request->input('reference');
        abort_unless(is_string($ref) && hash_equals($this->etat($request)['reference'], $ref), 409);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /** @return array{csrf:string,reference:string} */
    private function etat(Request $request): array
    {
        // La référence publique ne permet ni de s'authentifier ni de révoquer sans cookie et CSRF.
        return ['csrf' => $request->session()->token(), 'reference' => ConnexionNavigateur::referenceCollecte((string) $request->session()->get('connexion.id'))];
    }

    public function profil(Request $request): JsonResponse
    {
        $utilisateur = $request->user();

        return response()->json([...$this->etat($request), 'id' => $utilisateur->id, 'prenom' => $utilisateur->name,
            'statut' => 'actif', 'lotId' => null, 'site' => route('accueil'), 'compte' => route('mon-compte')]);
    }

    public function lieux(): JsonResponse
    {
        $sites = Campus::query()->publiques()->whereNotNull('latitude')->with('institution:id,name')->get()
            ->map(fn (Campus $site) => ['id' => $site->id, 'institutionId' => $site->institution_id, 'nom' => $site->institution->name,
                'genre' => 'campus', 'latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude]);

        return response()->json($sites);
    }

    public function ecoles(): JsonResponse
    {
        $liste = Campus::query()->publiques()->with('institution:id,name')->orderBy('public_number')->get()->groupBy('institution_id')
            ->map(fn ($sites) => ['id' => $sites->first()->institution_id, 'nom' => $sites->first()->institution->name,
                'sigle' => null, 'ville' => $sites->first()->city, 'sites' => $sites->count()])->values();

        return response()->json($liste);
    }

    public function aCompleter(Request $request, EcolesPresDuRelais $ecoles): JsonResponse
    {
        return response()->json($ecoles->lire($request->user()));
    }

    public function releves(Request $request, SuiviReleves $suivi): JsonResponse
    {
        return response()->json($suivi->lire($request->user()));
    }

    public function photos(Request $request, string $releve): JsonResponse
    {
        $rapport = $this->rapport($request->user(), $releve);

        return response()->json($rapport->photos->map(fn (SchoolReportPhoto $photo) => [
            'id' => $photo->id, 'role' => $photo->role, 'url' => route('terrain.image', [$releve, $photo]),
        ]));
    }

    public function image(Request $request, string $releve, string $photo, EnregistrerPieces $pieces): Response
    {
        return $pieces->lire($this->rapport($request->user(), $releve), $photo);
    }

    public function enregistrer(Request $request, RecevoirSignalement $action): JsonResponse
    {
        $auteur = $request->user();
        $request->validate(['id' => 'required|uuid', 'corrigeReleveId' => 'nullable|uuid', 'position' => 'present|nullable|array:latitude,longitude|required_array_keys:latitude,longitude',
            'precisionM' => 'nullable|prohibited_if:position,null',
            'niveaux' => 'present|array|list', 'prisLe' => 'required|string|max:40|date', 'formationsVues' => 'sometimes|array|list|max:100',
            'formationsVues.*' => 'array:cycle,titre,domaine,serie,diplome,rythmes,dureeAnnees,niveauDemande,ditLe',
            'formationsVues.*.titre' => 'required|string|max:200', 'formationsVues.*.cycle' => 'required|string|in_array:niveaux.*',
            'formationsVues.*.domaine' => 'nullable|string|max:80', 'formationsVues.*.serie' => 'nullable|string|max:40', 'formationsVues.*.diplome' => 'nullable|string|max:40',
            'formationsVues.*.rythmes' => 'array|list|max:3', 'formationsVues.*.rythmes.*' => 'in:jour,soir,weekend',
            'formationsVues.*.dureeAnnees' => 'nullable|numeric|min:0|max:20', 'formationsVues.*.niveauDemande' => 'nullable|string|max:160',
            'formationsVues.*.ditLe' => 'nullable|date', 'direction' => 'nullable|in:vue,absente,refus', 'cloture' => 'nullable|in:oui,non',
            'vusSurPlace' => 'sometimes|array|list|max:10', 'vusSurPlace.*' => 'distinct|in:electricite,eau,cantine,transport,bibliotheque,informatique,terrain_sport,cloture,autre,toilettes']);
        abort_if(DB::table('field_submissions')->where('id', $request->input('id'))->exists(), 409, 'Cet identifiant appartient déjà à un relevé.');
        // Un relevé repris de l'ancienne base reste corrigeable par son seul auteur.
        if ($request->filled('corrigeReleveId') && ! DB::table('field_submissions')
            ->where('id', $request->input('corrigeReleveId'))->where('relay_id', $auteur->id)->exists()) {
            $this->rapport($auteur, $request->input('corrigeReleveId'));
        }

        return $this->accuser($action->terrain($auteur, (string) $request->header('X-Relais-Auteur'), $request->json()->all()));
    }

    public function contact(Request $request, EnregistrerPieces $pieces): JsonResponse
    {
        return $this->accuser($pieces->contact($request->user(), $request->json()->all()));
    }

    public function deposer(Request $request, string $releve, string $photo, EnregistrerPieces $pieces): JsonResponse
    {
        return $this->accuser($pieces->photo($request->user(), $releve, $photo, $request));
    }

    public function diagnostic(Request $request): JsonResponse
    {
        $champs = $request->validate(['id' => 'required|uuid', 'code' => 'required|string|max:80|regex:/^[a-zA-Z0-9._-]+$/D', 'versionApp' => 'nullable|string|max:40']);
        // Ne pas importer le texte d'exception ni les renseignements sur l'appareil.
        $donnees = ['id' => $champs['id'], 'user_id' => $request->user()->id, 'code' => $champs['code'], 'version' => $champs['versionApp'] ?? null];
        $ajout = DB::table('relay_diagnostics')->insertOrIgnore($donnees + ['received_at' => now()]);
        abort_unless($ajout || DB::table('relay_diagnostics')->where($donnees)->exists(), 409);

        return response()->json(['reponse' => $ajout ? 'recu' : 'deja_recu'], $ajout ? 201 : 200);
    }

    private function rapport(User $auteur, string $id): SchoolReport
    {
        return SchoolReport::query()->where('origin', 'relais')->where('author_id', $auteur->id)->where('request_id', $id)->firstOrFail();
    }

    private function accuser(Model $objet): JsonResponse
    {
        return response()->json(['reponse' => $objet->wasRecentlyCreated ? 'recu' : 'deja_recu'], $objet->wasRecentlyCreated ? 201 : 200);
    }
}
