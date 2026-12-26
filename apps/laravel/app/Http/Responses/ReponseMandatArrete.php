<?php

namespace App\Http\Responses;

use App\Enums\PermissionEcole;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Une adresse fermée reste introuvable, mais dit pourquoi à la personne qui y avait accès, et à elle seule :
 * accès en pause, retiré ou arrivé à sa date, cours retiré, questions qui ne lui sont plus confiées.
 */
class ReponseMandatArrete
{
    public function __invoke(NotFoundHttpException $erreur, Request $request): Response|JsonResponse|null
    {
        $compte = $request->user();
        if (! $compte) {
            return null;
        }
        $texte = $this->coursArrete($request, $compte) ?? $this->accesArrete($request, $compte);
        if ($texte === null) {
            return null;
        }
        if ($request->expectsJson()) {
            // Un écran resté ouvert envoie sans changer de page : il lit la même phrase.
            return response()->json(['acces' => 'arrete', 'message' => $texte[1]], 404);
        }

        return response()->view('ecole.mandat-arrete', [
            'titre' => $texte[0], 'phrase' => $texte[1], 'envoi' => ! $request->isMethodSafe(),
            'suite' => $texte[2] ?? ['url' => route('mon-compte'), 'libelle' => 'Aller à Mon compte'],
        ], 404);
    }

    /** @return array{0: string, 1: string, 2?: array{url: string, libelle: string}}|null */
    private function accesArrete(Request $request, User $compte): ?array
    {
        $id = $request->route('mandat') ?? $request->query('mandat');
        if (is_string($id)) {
            $acces = Str::isUuid($id) ? $compte->schoolMemberships()->find($id) : null;

            return $acces && $this->arrete($acces) ? $this->arret($acces) : null;
        }
        $numero = $request->route('numero');
        $site = is_string($numero) && $request->routeIs('ecole.*') ? Campus::query()->where('public_number', $numero)->first() : null;
        if (! $site) {
            return null;
        }
        $acces = $compte->schoolMemberships()->covering($site)->orderByDesc('status_changed_at')->get();
        if ($acces->isNotEmpty() && $acces->every(fn (SchoolMembership $m): bool => $this->arrete($m))) {
            return $this->arret($acces->firstWhere('status', StatutMandat::Suspendu) ?? $acces->first());
        }
        if ($request->routeIs('ecole.page.questions.*') && SchoolMembership::query()->disponibles($compte)->covering($site)->exists()
            && ! SchoolMembership::query()->autorise($compte, PermissionEcole::RepondreQuestions)->covering($site)->exists()) {
            return ['Questions des parents', 'Les questions des parents ne vous sont pas confiées, ou ne le sont plus.',
                ['url' => route('ecole.page.espace', $numero), 'libelle' => 'Revenir à l’accueil de l’école']];
        }

        return null;
    }

    /** @return array{0: string, 1: string, 2: array{url: string, libelle: string}}|null */
    private function coursArrete(Request $request, User $compte): ?array
    {
        $id = $request->route('cours');
        $cours = is_string($id) && Str::isUuid($id) ? TeachingAssignment::query()->where('user_id', $compte->id)->find($id) : null;
        if (! $cours || ($cours->revoked_at === null && $cours->ends_at->isFuture())) {
            return null;
        }

        return ['Ce cours ne vous est plus ouvert', $cours->revoked_at ? 'Ce cours ne vous est plus confié.' : 'La période prévue pour ce cours est terminée.',
            ['url' => route('enseignement.index'), 'libelle' => 'Voir mes cours']];
    }

    private function arrete(SchoolMembership $acces): bool
    {
        return $acces->status !== StatutMandat::Actif || $acces->ends_at?->isPast();
    }

    /** @return array{string, string} */
    private function arret(SchoolMembership $acces): array
    {
        return $acces->status === StatutMandat::Suspendu && ! $acces->ends_at?->isPast()
            ? ['Accès en pause', 'Votre accès à cette école est en pause. Vous ne pouvez rien y lire ni y envoyer pour le moment.']
            : ['Accès terminé', 'Votre accès à cette école a pris fin. Vous ne pouvez plus rien y lire ni y envoyer.'];
    }
}
