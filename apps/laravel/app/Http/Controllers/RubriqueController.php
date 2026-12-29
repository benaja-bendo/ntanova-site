<?php

namespace App\Http\Controllers;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Pages\RetourEnLigne;
use App\Actions\Rubriques\CacherSurPhotoEnLigne;
use App\Actions\Rubriques\ComparerRubrique;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\DemandeEnAttente;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\MasquerPhoto;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Http\Middleware\RetourATraiter;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\Demandes\Place;
use App\Support\Enseignement;
use App\Support\InterventionAdmin;
use App\Support\MessageDeSuivi;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class RubriqueController extends Controller
{
    private const DEJA_ENVOYEE = 'Cette demande était déjà envoyée. Rien n’est parti deux fois.';

    public function __construct(
        private ProposerRubrique $proposer,
        private ResoudreMandatSite $resolution,
        private VerifierRepresentationSite $representation = new VerifierRepresentationSite,
    ) {}

    public function site(Request $request): View|RedirectResponse
    {
        $acteur = $request->user();
        [$site, $mandat, $rubrique, $redirectionSlug, $ancienneUrl] = $this->resoudreAvecRubrique($request);
        if ($mandat !== null && $site->public_number && ($ancienneUrl || $redirectionSlug)) {
            return redirect()->to(AdressesEcole::rubrique($site, $rubrique, $mandat), $redirectionSlug ? 301 : 302);
        }
        $site->loadMissing([
            'cycles' => fn ($q) => $q->actifs()->orderBy('cycle'),
            'programs' => fn ($q) => $q->actifs()->orderBy('title'),
            'media' => fn ($q) => $q->actifs()->orderBy('sort_order')->orderBy('id'),
            'institution.media' => fn ($q) => $q->actifs()->orderBy('id'),
        ]);

        $propositions = CampusSectionProposal::query()->where('campus_id', $site->id)
            ->where('section', $rubrique)
            ->when($mandat, fn ($q) => $q->pourEcole())
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(10, ['*'], 'suivi');

        // La même règle que le serveur à l'envoi : l'écran ne propose pas un geste qui finirait en refus.
        $peutCommun = $mandat === null || $this->proposer->peutCommun($acteur, $site, $mandat);
        $refusee = $mandat ? $this->aReprendre($request, $site, $rubrique) : null;

        $mediasMasques = CampusSectionProposal::query()->aSuivre()
            ->where('campus_id', $site->id)->where('section', 'photos')->where('urgent', true)
            ->pluck('target_key')->all();

        // Une demande de retrait part une fois : l'écran le dit à la place du bouton. Le mot et le logo sont communs aux sites.
        $retraitsDemandes = CampusSectionProposal::query()->aSuivre()->where('institution_id', $site->institution_id)
            ->when(! in_array($rubrique, ['mot_direction', 'photos'], true), fn ($q) => $q->where('campus_id', $site->id))
            ->where('section', $rubrique)->where('operation', 'retirer')->pluck('target_key')->all();

        $ecoleConfirme = ! $mandat && $this->representation->ecoleConfirme($site);
        $ouvertes = $mandat ? new Collection : DemandeEnAttente::ouvertes($site->id, $rubrique);

        return view('rubriques.site', compact('site', 'mandat', 'rubrique', 'propositions', 'peutCommun', 'mediasMasques', 'retraitsDemandes', 'ecoleConfirme') + [
            'personneNeRepond' => $ecoleConfirme && $this->representation->quiConfirme($site, $rubrique === 'mot_direction', $acteur->id)->isEmpty(),
            // Le formulaire reprend la demande qui attend, pas la page : la corriger ne la perd pas.
            'attente' => $refusee->payload['apres'] ?? DemandeEnAttente::contenu($ouvertes) ?? [],
            'reprise' => $refusee ? ['cible' => $refusee->target_key, 'le' => $refusee->decided_at, 'motif' => (string) (collect($refusee->dialogue)->where('geste', 'refuser')->last()['texte'] ?? '')] : null,
            'annonceAttente' => DemandeEnAttente::annonce($ouvertes),
            'relecture' => ! $mandat,
            'cacheEnLigne' => ! $mandat && CacherSurPhotoEnLigne::permis($acteur) && $site->private_status === 'ouvert',
            'decision' => ! $mandat && $acteur->peutEnInterne('decider'),
            'publication' => ! $mandat && $acteur->peutEnInterne('publier'),
            'peutPublierFondateur' => ! $mandat && $acteur->peutEnInterne('publier_sans_compte'),
            'sansRepresentation' => ! $mandat && $this->representation->estSansRepresentation($site),
            'blocage' => $mandat ? null : $this->representation->blocage($site)['motif'] ?? null,
            'jour' => ContenuRubrique::jour(),
            'photosReleve' => $rubrique === 'photos' && ! $mandat && $acteur->peutEnInterne('decider')
                ? $this->proposer->photosAChoisir($acteur, $site->id) : collect(),
            // Le mot vient de la direction : sans compte, il ne se propose pas ; déjà en ligne, il se relit et se retire.
            'motFerme' => ! $mandat && ! $this->representation->aUnCompte($site),
            'horairesEnCours' => $rubrique === 'enseignement'
                ? PageProposal::query()->where('campus_id', $site->id)->whereIn('status', PageProposal::EN_COURS)->first() : null,
        ]);
    }

    /** La demande refusée que l'école rouvre pour la corriger : la sienne, sur cette rubrique, et rien d'autre. */
    private function aReprendre(Request $request, Campus $site, string $rubrique): ?CampusSectionProposal
    {
        $id = $request->query('reprendre');
        $item = is_string($id) && Str::isUuid($id) ? CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', $rubrique)
            ->where('status', 'refusee')->where('operation', 'enregistrer')->find($id) : null;

        return $item?->parEcole() ? $item : null;
    }

    public function enregistrer(Request $request): RedirectResponse|JsonResponse
    {
        [$site, $mandat, $rubrique] = $this->resoudreAvecRubrique($request);
        $retour = AdressesEcole::rubrique($site, $rubrique, $mandat);
        // La page se rouvre avec tout ce qui a été écrit, sauf la photo : un navigateur ne rend jamais un fichier.
        $rendre = fn (string $ancre = ''): RedirectResponse => redirect($retour.$ancre)->withInput($request->except('fichier'))->with('saisie_rendue', true);
        if (in_array($request->post('ajouter'), ['openings', 'class_sizes'], true)) {
            return $rendre('#ajout-'.$request->post('ajouter'));
        }
        try {
            $item = $this->proposer->enregistrer(
                $request->user(),
                $site->id,
                $rubrique,
                $mandat?->id,
                $request->post(),
                $request->file('fichier'),
            );
        } catch (ValidationException $erreur) {
            // Déjà arrivée, sans que la réponse revienne au navigateur : la renvoyer n'est pas une erreur.
            if ($request->expectsJson() && $erreur->status === ContenuRubrique::PHOTO_DEJA_ENVOYEE && $mandat !== null) {
                return $this->photosArrivees($request, $site);
            }
            if ($request->expectsJson()) {
                throw $erreur;
            }

            return $rendre()->withErrors($erreur->validator);
        }
        if ($request->expectsJson() && $mandat !== null) {
            return $this->photosArrivees($request, $site);
        }
        $this->suivre($request, $item);

        $seul = $this->fondateurSeul($request, $site, $rubrique);
        $aPublier = $seul && $site->publication === Publication::Publiee;
        $message = match (true) {
            ! $item->wasRecentlyCreated => self::DEJA_ENVOYEE,
            $item->direct_publication => 'Modifications enregistrées et visibles tout de suite sur la page publique.',
            $mandat !== null => 'Demande envoyée pour vérification. La page publique reste inchangée avant validation.',
            $item->assistee() => CampusSectionProposal::ENVOYEE,
            $rubrique === 'photos' && $seul => $this->photoPrete($site),
            $aPublier => 'Correction prête, pas encore en ligne. Vérifie-la, puis publie-la plus bas.',
            $site->publication === Publication::Brouillon => 'C’est enregistré. Cela paraîtra avec '.$site->miseEnLigne().' de la page.',
            default => 'Proposition envoyée en relecture. La page publique reste inchangée avant validation.',
        };

        if ($request->post('retour_hub')) {
            return redirect(AdressesEcole::maPage($site, $mandat))->with('status', $message);
        }

        return redirect($retour.$this->ancre($item, $aPublier))->with('status', $message.$this->remplace($item));
    }

    /** Des photos envoyées l'une après l'autre : la page se rouvre après la dernière, avec un seul mot pour toutes. Le nombre vient de la base. */
    private function photosArrivees(Request $request, Campus $site): JsonResponse
    {
        $arrivees = CampusSectionProposal::photosEnvoyees($site, $request->user());
        $lot = $arrivees - $request->integer('avant');
        $direct = $site->peutPublierDirectement(InterventionAdmin::pourInstitution($request->user(), $site->institution_id, $request) !== null);
        $request->session()->flash('status', $direct
            ? ($lot > 1 ? 'Vos '.$lot.' photos sont publiées sur la page publique.' : 'Votre photo est publiée sur la page publique.')
            : ($lot > 1 ? 'Vos '.$lot.' photos sont envoyées. NTanova les vérifiera.' : 'Votre photo est envoyée. NTanova la vérifiera.').' Votre page ne change pas avant.');

        return response()->json(['arrivees' => $arrivees]);
    }

    /** Ouverte depuis « À traiter » ou un dossier, la place suit la demande qui vient de remplacer la sienne. */
    private function suivre(Request $request, CampusSectionProposal $item): void
    {
        $cle = 'rubriques.'.$item->id;
        $sienne = Place::portee($request)?->demande;
        array_any($item->remplacees, fn (CampusSectionProposal $ancienne): bool => $sienne === 'rubriques.'.$ancienne->id)
            ? RetourATraiter::remplacer($request, $cle) : RetourATraiter::naitre($request, $cle);
    }

    /** Seulement ce que cet envoi vient de changer : le reste de la demande se lit plus bas. */
    private function remplace(CampusSectionProposal $item): string
    {
        $ancienne = Arr::last($item->remplacees);

        if ($ancienne === null) {
            return '';
        }
        if ($ancienne->operation === 'retirer') {
            return ' Cet envoi remplace la demande de retrait précédente.';
        }
        $change = app(ComparerRubrique::class)->entreDemandes($ancienne, $item);
        // La ponctuation de la fin est celle de la phrase, pas celle de la valeur citée.
        $cite = fn (?string $valeur): string => $valeur === null ? 'vide' : '« '.Str::limit(rtrim($valeur, ' .'), 59, '…').' »';
        $dits = array_map(fn (string $champ, ?string $avant): string => $champ.' avant : '.$cite($avant), array_keys($change), $change);
        $reste = count($dits) - 2;

        return ' Cet envoi remplace la demande précédente.'.($dits === [] ? '' : ' '.implode(' ; ', array_slice($dits, 0, 2))
            .($reste > 0 ? ' ; et '.Enseignement::nombre($reste, 'autre', 'autres') : '').'.');
    }

    /** Les zones à cacher sur une photo pas encore publiée. */
    public function masques(Request $request, MasquerPhoto $masquer, string $site, string $proposition): RedirectResponse
    {
        $retour = $request->post('retour') === 'index' ? route('admin.rubriques.index') : route('admin.rubriques.site', [$site, 'photos']);
        try {
            $item = $masquer->handle($request->user(), $site, $proposition, (int) $request->post('revision'), (string) $request->post('zones'));
        } catch (ValidationException $erreur) {
            return redirect($retour.'#demande-'.$proposition)->withErrors($erreur->validator);
        }

        // Sans ancre : le message s'affiche sous l'aperçu et prend le curseur, là où la personne travaillait.
        return redirect($retour)->with('zones', $item->id);
    }

    /** Une photo prise par un relais, choisie pour la page. */
    public function photoDuReleve(Request $request, string $site, string $photo): RedirectResponse
    {
        $retour = route('admin.rubriques.site', [$site, 'photos']);
        try {
            $item = $this->proposer->photoDuReleve($request->user(), $site, $photo, $request->post());
        } catch (ValidationException $erreur) {
            return redirect($retour.'#releve-'.$photo)->withErrors(['releve-'.$photo => $erreur->validator->errors()->first()]);
        }
        RetourATraiter::naitre($request, 'rubriques.'.$item->id);

        return redirect($retour.$this->ancre($item))->with('status', $item->assistee() ? CampusSectionProposal::ENVOYEE : $this->photoPrete($item->campus));
    }

    private function photoPrete(Campus $site): string
    {
        return $site->publication === Publication::Publiee
            ? 'Photo prête, pas encore en ligne. Vérifie comment elle paraîtra.'
            : 'Photo prête. Elle paraîtra avec '.$site->miseEnLigne().' de la page.';
    }

    /** Personne d'autre ne relira : les messages le disent. */
    private function fondateurSeul(Request $request, Campus $site, string $rubrique): bool
    {
        return in_array($rubrique, PublierBrouillon::RUBRIQUES_ADMISSIBLES, true)
            && $request->user()->peutEnInterne('publier_sans_compte') && $this->representation->estSansRepresentation($site);
    }

    /** NTanova voit aussitôt ce que deviendra la page, et le bouton qui publie, sans les chercher plus bas. */
    private function ancre(CampusSectionProposal $item, bool $seul = false): string
    {
        return match (true) {
            $item->membership_id !== null || ($item->section !== 'photos' && ! $seul) => '',
            ($item->payload['apres']['kind'] ?? null) === 'cover' => '#cadrage-'.$item->id,
            default => '#demande-'.$item->id,
        };
    }

    public function retirer(Request $request): RedirectResponse
    {
        [$site, $mandat, $rubrique] = $this->resoudreAvecRubrique($request);
        $retour = AdressesEcole::rubrique($site, $rubrique, $mandat);
        $cible = $request->validate(['cible' => 'required|string|max:120'])['cible'];
        $item = $this->proposer->retirer($request->user(), $site->id, $rubrique, $cible, $mandat?->id);
        $this->suivre($request, $item);

        $seul = $site->publication === Publication::Publiee && $this->fondateurSeul($request, $site, $rubrique);

        return redirect($retour.$this->ancre($item, $seul))->with('status', match (true) {
            ! $item->wasRecentlyCreated => self::DEJA_ENVOYEE,
            $item->direct_publication => 'Élément retiré de la page publique.',
            $mandat !== null => 'Demande de retrait envoyée pour vérification.',
            $item->assistee() => CampusSectionProposal::ENVOYEE,
            $seul => 'Retrait prêt, pas encore fait. Confirme-le plus bas.',
            default => 'Demande de retrait envoyée en relecture.',
        }.$this->remplace($item));
    }

    public function agir(Request $request, SuivreRubrique $suivi): RedirectResponse
    {
        [$site, $mandat] = $this->resoudreSite($request);
        $propositionId = (string) $request->route('proposition');
        try {
            $suivi->agir($request->user(), $site->id, $propositionId, $mandat?->id, $request->post());
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator)
                ->withInput(['demande' => $propositionId] + array_filter($request->only(['geste', 'message']), is_string(...)));
        }

        $geste = (string) $request->post('geste');
        $item = CampusSectionProposal::query()->findOrFail($propositionId);
        [$message, $ancre] = $geste === 'approuver'
            ? MessageDeSuivi::apresAccord($item, $item->campus, $request->user())
            : [MessageDeSuivi::apresGeste($geste, $mandat !== null, app(RetourEnLigne::class)->quoi($item, $item->campus)), ''];
        if ($mandat === null && $request->post('retour') === 'index') {
            return redirect(route('admin.rubriques.index').$ancre)->with('status', $message)->with(MessageDeSuivi::TRAITEE, $geste === 'refuser' ? $propositionId : null);
        }
        $reponse = $mandat ? CampusSectionProposal::REPONSES[$geste] ?? null : null;
        if ($reponse !== null) {
            return redirect(AdressesEcole::maPage($site, $mandat))->with('status', $geste === 'confirmer' ? DesaccordOuvert::apresConfirmation($site, $reponse) : $reponse);
        }

        return redirect(AdressesEcole::rubrique($site, $item->section, $mandat).$ancre)->with('status', $message);
    }

    public function apercu(Request $request, ElementRubrique $element): BinaryFileResponse
    {
        $acteur = $request->user();
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [$site, $mandat] = $this->resolution->pourPermission(
                $acteur,
                $numero,
                PermissionEcole::ProposerSite,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
            );
        } else {
            $siteId = (string) $request->route('site');
            $mandatId = $request->route('mandat') ? (string) $request->route('mandat') : null;
            if ($mandatId === null) {
                abort_unless($acteur->peutEnInterne('relire') || $acteur->peutEnInterne('publier'), 403);
                $site = Campus::query()->active()->findOrFail($siteId);
                $mandat = null;
            } else {
                [$site, $mandat] = $this->proposer->site($acteur, $siteId, $mandatId);
            }
        }

        $enLigne = $request->query('image') === 'avant';
        $item = CampusSectionProposal::query()
            ->where('campus_id', $site->id)
            ->where('section', 'photos')
            ->when(! $enLigne, fn ($q) => $q->where('operation', 'enregistrer'))
            ->when($mandat, fn ($q) => $q->pourEcole())
            ->findOrFail((string) $request->route('proposition'));

        if ($enLigne) {
            // La photo remplacée ou retirée, tant qu'elle est en ligne. Masquée d'urgence, seule l'équipe qui décide la revoit.
            $media = $element->photoEnLigne($item, $site);
            abort_if($media === null || ($mandat && ComparerRubrique::masquee($media)), 404);
            $fichier = $media->only(['thumb_path', 'storage_path', 'thumb_sha256', 'sha256']);
        } elseif (! $mandat && $request->query('image') === 'original' && MasquerPhoto::permis($request->user(), $item)) {
            // Seul l'écran qui pose les zones relit la photo d'avant, en entier.
            $fichier = Arr::only($item->payload['fichier'] ?? [], ['storage_path', 'sha256']);
        } else {
            $fichier = $item->payload['fichier_masque'] ?? $item->payload['fichier'] ?? null;
        }
        $cle = is_array($fichier) ? ($fichier['thumb_path'] ?? $fichier['storage_path'] ?? null) : null;
        $empreinte = is_array($fichier) ? ($fichier['thumb_sha256'] ?? $fichier['sha256'] ?? null) : null;

        return self::servir($cle, $empreinte, $enLigne);
    }

    /** Une image privée ne part que si le fichier est bien celui qui a été vérifié. */
    public static function servir(mixed $cle, mixed $empreinte, bool $enLigne = false): BinaryFileResponse
    {
        $disque = Storage::disk('local');
        abort_unless(
            is_string($cle) && is_string($empreinte) && ! str_contains($cle, '..') && ($enLigne || str_starts_with($cle, 'media/propositions/')) && $disque->exists($cle),
            404,
        );
        $chemin = $disque->path($cle);
        abort_unless(hash_equals($empreinte, hash_file('sha256', $chemin)) && mime_content_type($chemin) === 'image/webp', 404);

        return response()->file($chemin, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array{0:Campus,1:?SchoolMembership,2:string,3:bool,4:bool} */
    private function resoudreAvecRubrique(Request $request): array
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $slug = (string) $request->route('slug');
            $rubrique = CampusSectionProposal::depuisSlug($slug);
            abort_if($rubrique === null, 404);
            $mandatSouhaite = $request->query('mandat');
            [$site, $mandat] = $this->resolution->pourPermission(
                $request->user(),
                $numero,
                PermissionEcole::ProposerSite,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
            );

            return [$site, $mandat, $rubrique, $slug !== CampusSectionProposal::slugPour($rubrique), false];
        }

        $rubrique = (string) $request->route('rubrique');
        $mandatId = $request->route('mandat') ? (string) $request->route('mandat') : null;
        [$site, $mandat] = $this->proposer->site($request->user(), (string) $request->route('site'), $mandatId);

        return [$site, $mandat, $rubrique, false, $mandat !== null];
    }

    /** @return array{0:Campus,1:?SchoolMembership} */
    private function resoudreSite(Request $request): array
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');

            return $this->resolution->pourPermission(
                $request->user(),
                $numero,
                PermissionEcole::ProposerSite,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
            );
        }

        return $this->proposer->site(
            $request->user(),
            (string) $request->route('site'),
            $request->route('mandat') ? (string) $request->route('mandat') : null,
        );
    }
}
