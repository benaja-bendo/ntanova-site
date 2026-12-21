<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Messages\Entretien;
use App\Actions\Messages\Formulaire;
use App\Actions\Messages\Retirer;
use App\Actions\Messages\Traiter;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\PublicRequest;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class MessagesController
{
    /** La liste n'a pas besoin de déchiffrer le texte ni les coordonnées. */
    public function index(Request $request, Entretien $entretien): View
    {
        $choix = $request->query();
        $nature = $choix['nature'] ?? '';
        $etat = $choix['etat'] ?? 'a_traiter';
        $reference = $choix['reference'] ?? '';
        abort_unless(is_string($nature) && ($nature === '' || isset(Formulaire::NATURES[$nature]))
            && is_string($etat) && ($etat === 'a_traiter' || $etat === 'tous' || isset(Traiter::ETATS[$etat]))
            && is_string($reference) && strlen($reference) <= 11, 400);

        $requete = PublicRequest::query()->select([
            'id', 'state', 'kind', 'row_version', 'received_at', 'opened_at', 'current_revision', 'reply_state',
            'notice_error', 'notice_due_at', 'notified_at', 'decision', 'closed_at', 'spam_since',
        ]);
        if ($reference !== '') {
            $requete->whereKey(strtoupper(trim($reference)));
        } else {
            if ($nature !== '') {
                $requete->where('kind', $nature);
            }
            if ($etat === 'a_traiter') {
                $requete->whereIn('state', ['recue', 'ouverte', 'en_attente']);
            } elseif ($etat !== 'tous') {
                $requete->where('state', $etat);
            }
        }
        $messages = $requete->orderByRaw("case when kind='retrait' then 0 else 1 end")
            ->orderBy('received_at')->orderBy('id')->paginate(20)->appends(compact('nature', 'etat', 'reference'));

        return view('admin.messages.index', [
            ...compact('messages', 'nature', 'etat', 'reference'), 'alertes' => $entretien->alertes(),
        ]);
    }

    /** Le lien d'une notification ne fige rien par simple GET. Il faut choisir d'ouvrir. */
    public function detail(string $reference, Retirer $retirer): View
    {
        $message = PublicRequest::query()->findOrFail($reference);
        $etape = $site = null;
        $photos = [];
        if ($message->opened_at) {
            $site = $message->campus_id ? Campus::withTrashed()->whereKey($message->campus_id)->first() : null;
            $etape = $retirer->etape($message);
            if ($site && $etape === 'retirer') {
                $photos = CampusMedia::query()->where(fn ($q) => $q->where('campus_id', $site->id)
                    ->orWhere('institution_id', $site->institution_id))->orderBy('sort_order')
                    ->get(['id', 'public_code', 'kind', 'retired_at']);
            }
        }

        return view('admin.messages.detail', compact('message', 'site', 'etape', 'photos'));
    }

    public function agir(Request $request, string $reference, Traiter $traiter): RedirectResponse
    {
        $retour = route('admin.messages.detail', $reference);
        $validation = Validator::make($request->request->all(), [
            'version' => 'required|integer|min:1', 'geste' => 'required|string|max:32',
            'decision' => 'nullable|string|max:32', 'note' => 'nullable|string|max:300',
            'jour' => 'nullable|date_format:Y-m-d', 'numero' => 'nullable|regex:/^[1-9][0-9]{5}$/D',
            'vers' => 'nullable|string|max:12', 'controle' => 'nullable|string|max:16',
            'precisions' => 'nullable|string|max:160', 'cibles' => 'nullable|array|list|max:5',
            'cibles.*' => ['string', 'distinct', Rule::in(array_keys(Retirer::CIBLES))],
            'photo' => 'nullable|uuid', 'texteRelu' => 'sometimes|accepted',
            'execution' => 'nullable|regex:/^[0-9]{1,20}$/D', 'production' => 'nullable|date_format:Y-m-d', 'essai' => 'nullable|date_format:Y-m-d',
        ]);
        if ($validation->fails()) {
            return redirect($retour)->withErrors(['demande' => 'Vérifie les champs renseignés. Le geste n’a pas été enregistré.']);
        }
        $champs = $validation->validated();
        try {
            $message = $traiter->handle($request->user(), $reference, (int) $champs['version'], $champs['geste'], $champs);
        } catch (DomainException $e) {
            return redirect($retour)->withErrors(['demande' => $e->getMessage()]);
        }

        return to_route('admin.messages.detail', $message->id)->with('status', 'Geste enregistré.');
    }
}
