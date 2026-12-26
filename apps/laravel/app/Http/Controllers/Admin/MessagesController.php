<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\ReconnaitreEcole;
use App\Actions\Messages\AvancerRetrait;
use App\Actions\Messages\Entretien;
use App\Actions\Messages\MenerAUneEcole;
use App\Actions\Messages\MotsDesMessages;
use App\Actions\Messages\Retirer;
use App\Actions\Messages\Traiter;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\PublicRequest;
use App\Support\Acces\Consequence;
use App\Support\Acces\Relecture;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class MessagesController
{
    /** La liste nomme l'école ; elle ne déchiffre ni le texte ni les coordonnées. */
    public function index(Request $request, Entretien $entretien): View
    {
        $choix = $request->query();
        $nature = $choix['nature'] ?? '';
        $etat = $choix['etat'] ?? 'a_traiter';
        $reference = $choix['reference'] ?? '';
        abort_unless(is_string($nature) && ($nature === '' || isset(MotsDesMessages::NATURES[$nature]))
            && is_string($etat) && ($etat === 'a_traiter' || $etat === 'tous' || isset(Traiter::ETATS[$etat]))
            && is_string($reference) && strlen($reference) <= 20, 400);

        $enCours = ['recue', 'ouverte', 'en_attente'];
        $deLEtat = fn (Builder $q) => $etat === 'tous' ? $q : $q->whereIn('state', $etat === 'a_traiter' ? $enCours : [$etat]);
        $requete = PublicRequest::query()->select([
            'id', 'state', 'kind', 'campus_id', 'received_at', 'opened_at', 'reply_state', 'notice_error', 'notified_at', 'decision', 'closed_at',
        ])->with('campus.institution');
        if ($reference !== '') {
            $requete->whereKey(strtoupper(trim($reference)));
        } else {
            $deLEtat($requete)->when($nature !== '', fn (Builder $q) => $q->where('kind', $nature));
        }
        // À traiter : les retraits, puis le plus ancien ; ce qui est en attente vient après. Une fois classé, le plus récent d'abord.
        $etat === 'a_traiter' && $reference === ''
            ? $requete->orderByRaw("case when kind = 'retrait' and decision is null then 0 else 1 end")->orderByRaw("state = 'en_attente'")->orderBy('received_at')
            : $requete->orderByRaw('coalesce(closed_at, received_at) desc');
        $nombres = $deLEtat(PublicRequest::query())->toBase()->selectRaw('kind, count(*) as nombre')->groupBy('kind')->pluck('nombre', 'kind');

        return view('admin.messages.index', [
            ...compact('nature', 'etat', 'reference'), 'messages' => $requete->orderBy('id')->paginate(20)->appends(array_filter(compact('nature', 'etat', 'reference'))),
            'nombres' => ['tout' => (int) $nombres->sum()] + array_map(fn (string $cle): int => (int) ($nombres[$cle] ?? 0), array_combine(array_keys(MotsDesMessages::FILTRES), array_keys(MotsDesMessages::FILTRES))),
            'alertes' => $entretien->alertes(),
        ]);
    }

    /** Le lien d'une notification ne fige rien par simple GET. Il faut choisir d'ouvrir. */
    public function detail(Request $request, string $reference, Retirer $retirer, AvancerRetrait $avancer, MenerAUneEcole $ecoles, RetirerAncienneValeur $anciennes): View
    {
        $message = PublicRequest::query()->findOrFail($reference);
        $etape = $site = null;
        $enLigne = $visibles = $restes = $textes = [];
        $autreChose = false;
        if ($message->opened_at) {
            $site = $message->campus_id ? Campus::withTrashed()->with('institution')->whereKey($message->campus_id)->first() : null;
            $etape = $message->state === 'ouverte' ? $retirer->etape($message) : null;
            $visibles = $retirer->visibles($message, $site, $request->user());
            $textes = $retirer->textes($message, $site);
            $autreChose = $message->state === 'ouverte' && $retirer->autreChose($message, $site, $request->user());
            $restes = $avancer->restes($message);
            // Un prix se retire sur l'écran des accords : la demande y mène, pour qui peut l'ouvrir.
            if ($site && ! $site->trashed() && $message->kind === 'retrait' && ! $message->decision && $request->user()->peutEnInterne('publier')) {
                $enLigne = array_values(array_filter(RubriquePublique::cases(), fn (RubriquePublique $rubrique): bool => $anciennes->montre($site, $rubrique)
                    && ! ($rubrique === RubriquePublique::Telephone && $etape !== 'verifier')));
            }
        }

        return view('admin.messages.detail', [
            ...compact('message', 'site', 'etape', 'enLigne', 'visibles', 'textes', 'autreChose', 'restes'), 'faits' => $avancer->faits($message),
            'attendEcole' => MenerAUneEcole::attend($message), 'proches' => $ecoles->proches($message),
        ]);
    }

    /** « C'est la même » finit ici. Les autres réponses ouvrent la création du catalogue, déjà remplie. */
    public function ecole(Request $request, string $reference, MenerAUneEcole $ecoles): RedirectResponse
    {
        abort_unless($request->user()->traiteLesMessages(), 403);
        $champs = $request->validate(['version' => 'required|integer|min:1', ...ReconnaitreEcole::REPONSE]);
        $message = PublicRequest::query()->findOrFail($reference);
        $choix = ReconnaitreEcole::choix($champs['reponse'] ?? null);
        abort_unless(MenerAUneEcole::attend($message) && $message->row_version === (int) $champs['version'], 409, 'Ce message a changé entre-temps. Rien n’a été écrasé.');
        if (($choix['geste'] ?? null) === 'meme') {
            $message = $ecoles->rattacher($request->user(), $message, $choix['site'], creee: false);

            return to_route('admin.messages.detail', $message)->with('status', 'Rien n’a été créé : cette école est déjà enregistrée.'.MenerAUneEcole::suite($message));
        }
        $saisie = $ecoles->saisie($message);

        return to_route('admin.catalogue.ajouter', $choix ? ['ecole' => $choix['site']->institution_id] : [])->withInput($choix
            ? ['nom' => null] + $saisie
            : $saisie + Arr::only($champs, ['reponse', 'raison', 'vues']));
    }

    public function agir(Request $request, string $reference, Traiter $traiter, Retirer $retirer): RedirectResponse
    {
        $retour = route('admin.messages.detail', $reference);
        $champs = $request->validate([
            'version' => 'required|integer|min:1', 'geste' => 'required|string|max:32',
            'decision' => 'nullable|string|max:32', 'note' => 'nullable|string|max:300', 'reponse' => 'nullable|string|max:12',
            'jour' => 'nullable|date_format:Y-m-d', 'numero' => 'nullable|regex:/^[1-9][0-9]{5}$/D',
            'vers' => 'nullable|string|max:12', 'controle' => 'nullable|string|max:16', 'precisions' => 'nullable|string|max:160',
            'quoi' => 'nullable|string|max:16', 'cible' => 'nullable|string|max:40', 'relu' => 'nullable|boolean',
        ], [
            'note.max' => 'Cette note est trop longue : 300 caractères au plus.', 'precisions.max' => 'Cette précision est trop longue : 160 caractères au plus.',
            'jour.date_format' => 'Écris le jour en entier, par exemple 24/12/2026.', 'numero.regex' => 'Le numéro d’une école a six chiffres.',
        ]);
        $jouer = fn (): PublicRequest => $traiter->handle($request->user(), $reference, (int) $champs['version'], $champs['geste'], $champs);
        try {
            if ($champs['geste'] === 'retirer') {
                $relecture = Relecture::demander($request, $jouer, fn (): Consequence => $retirer->consequence(
                    PublicRequest::query()->findOrFail($reference), $champs['quoi'] ?? '', $champs['cible'] ?? '', $request->user()));
                if ($relecture !== null) {
                    return $relecture;
                }
            }
            $message = $jouer();
        } catch (DomainException $e) {
            return redirect($retour)->withInput($request->only(['formulaire', 'decision', 'note', 'reponse', 'jour', 'numero', 'controle', 'precisions']))->withErrors(['demande' => $e->getMessage()]);
        } catch (ValidationException $e) {
            // Le retrait lui-même a refusé : une seule phrase, au même endroit.
            return redirect($retour)->withErrors(['demande' => Arr::first(Arr::flatten($e->errors()))]);
        }
        $dit = Traiter::dit($champs['geste'], $message, $champs['quoi'] ?? null);
        $cible = $message->state === 'close' || $message->state === 'indesirable' ? to_route('admin.messages.index') : to_route('admin.messages.detail', $message->id);

        return $dit === null ? $cible : $cible->with('status', $dit);
    }
}
