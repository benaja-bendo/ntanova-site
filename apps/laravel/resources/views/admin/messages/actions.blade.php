@use('App\Actions\Messages\Traiter')
@use('App\Actions\Messages\Formulaire')
@if(!$message->opened_at)<button name="geste" value="ouvrir">Ouvrir la demande</button>@endif
@if($message->state==='indesirable')
    <button name="geste" value="restaurer">Restaurer la demande</button>
@elseif($message->state==='close')
    <button name="geste" value="rouvrir">Rouvrir la demande</button>
@elseif($message->state==='en_attente')
    <button name="geste" value="reprendre">Reprendre le traitement</button>
@elseif($message->state==='ouverte' && $message->opened_at)
    @if($message->kind!=='contact' && !isset($message->handling['removal']['targets']) && (!$site || $site->public_number))
        <label for="numero">Nº de la fiche concernée</label>
        <input id="numero" name="numero" inputmode="numeric" maxlength="6" value="{{ $site?->public_number }}">
        <button name="geste" value="rattacher">Mettre à jour le rattachement</button>
    @endif
    @if($etape)@include('admin.messages.retrait')@endif
    @if(Traiter::DECISIONS[$message->kind] && !isset(Traiter::LIBELLES[$message->decision]))
        <label for="decision">Décision</label>
        <select id="decision" name="decision">
            <option value="">Choisir</option>
            @foreach(Traiter::DECISIONS[$message->kind] as $cle=>$texte)<option value="{{ $cle }}" @selected($message->decision===$cle)>{{ $texte }}</option>@endforeach
        </select>
        <label for="note">Note interne pour un refus ou une école introuvable</label>
        <textarea name="note" id="note" maxlength="300">{{ $message->handling['decision_note'] ?? '' }}</textarea>
        <button name="geste" value="decider">Enregistrer la décision</button>
    @endif
    @if(!$message->decision && isset(Traiter::REORIENTATIONS[$message->kind]) && !isset($message->handling['removal']['outcome']))
        <label for="vers">Transmettre à un autre service</label>
        <select id="vers" name="vers">
            <option value="">Choisir</option>
            @foreach(Traiter::REORIENTATIONS[$message->kind] as $cle)
                @if($cle!=='retrait' || $message->reply_channel!=='non')<option value="{{ $cle }}">{{ Formulaire::NATURES[$cle] }}</option>@endif
            @endforeach
        </select>
        <button name="geste" value="reorienter">Créer une demande liée</button>
    @endif
    @if($message->decision && $message->reply_state==='a_faire')
        <p>Contactez la personne par le moyen demandé avant d’enregistrer la réponse. Cette action n’envoie aucun message.</p>
        <label for="jour">Date de réponse</label><input id="jour" type="date" name="jour">
        <button name="geste" value="repondre">Enregistrer la réponse donnée</button>
        <button name="geste" value="impossible">Signaler une réponse impossible</button>
    @elseif($message->decision)
        <button name="geste" value="clore">Clore la demande</button>
    @endif
    <button name="geste" value="attendre">Mettre en attente</button>
    {{-- Une fiche en brouillon n'a pas de numéro à corriger : la détacher est un geste à part, jamais le bouton d'une touche Entrée. --}}
    @if($message->kind==='absente' && $site && !$site->public_number)<button name="geste" value="rattacher">Ce n’est pas la bonne école : la détacher</button>@endif
@endif
@if($message->notice_error && !in_array($message->state,['indesirable','close']))
    <button name="geste" value="relancer">Relancer l’alerte interne</button>
@endif
