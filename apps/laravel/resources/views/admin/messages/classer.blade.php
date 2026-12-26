@use('App\Actions\Messages\Traiter')
{{-- Répondre, décider et classer : un seul envoi. --}}
@php
    $ici = $repris === 'classer';
    $choix = $fixe || $message->kind === 'contact' ? [] : Traiter::DECISIONS[$message->kind];
    $choix = $attendEcole ? array_intersect_key($choix, array_flip(Traiter::AVEC_NOTE)) : $choix;
    $choix = $message->kind === 'absente' && $message->decision ? [] : $choix;
    $repondre = $message->reply_state === 'a_faire';
@endphp
<section class="dossier" aria-labelledby="titre-classer">
    <h2 id="titre-classer">{{ $repondre ? 'Répondre et classer' : ($attendEcole ? 'Classer sans créer d’école' : 'Classer') }}</h2>
    <form method="post" action="{{ $agir }}" @if ($ici) id="saisie" data-non-envoye @endif>
        @csrf
        <input type="hidden" name="version" value="{{ $message->row_version }}">
        <input type="hidden" name="formulaire" value="classer">
        @if ($choix)
            @php($decision = $ici ? old('decision') : $message->decision)
            <fieldset>
                <legend>Qu’as-tu décidé ?</legend>
                @foreach ($choix as $cle => $texte)<label><input type="radio" name="decision" value="{{ $cle }}" required @checked($decision === $cle)> {{ $texte }}</label>@endforeach
            </fieldset>
            <x-ui.champ nom="note" libelle="Pourquoi, si ce n’est pas retenu" aide="Facultatif. Reste entre nous." :lignes="2" maxlength="300">{{ $ici ? old('note') : ($message->handling['decision_note'] ?? '') }}</x-ui.champ>
        @endif
        @if ($repondre)
            <p>Écris-lui {{ $message->reply_channel === 'whatsapp' ? 'sur WhatsApp' : 'par e-mail' }} : <strong class="wrap-anywhere">{{ $message->reply_channel === 'whatsapp' ? str_replace(' ', "\u{A0}", \App\Support\TelephoneCongo::lisible($coordonnee) ?? $coordonnee) : $coordonnee }}</strong>. NTanova n’envoie rien à ta place.</p>
            <fieldset>
                <legend>As-tu répondu ?</legend>
                <label><input type="radio" name="reponse" value="faite" required @checked($ici && old('reponse') === 'faite')> J’ai répondu</label>
                <label><input type="radio" name="reponse" value="impossible" required @checked($ici && old('reponse') === 'impossible')> Impossible de la joindre</label>
            </fieldset>
            <x-ui.champ nom="jour" libelle="Jour de ta réponse" type="date" value="{{ ($ici ? old('jour') : null) ?? now('Africa/Brazzaville')->toDateString() }}" min="{{ $message->received_at->timezone('Africa/Brazzaville')->toDateString() }}" max="{{ now('Africa/Brazzaville')->toDateString() }}"/>
        @elseif ($message->reply_state === 'non_demandee')
            <p>Aucune réponse demandée.</p>
        @endif
        <x-ui.bouton name="geste" value="classer">Classer ce message</x-ui.bouton>
    </form>
</section>
