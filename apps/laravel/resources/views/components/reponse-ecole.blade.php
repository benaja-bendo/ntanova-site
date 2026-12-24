@props(['item', 'action', 'autorise' => true])
{{-- L'école répond à une correction préparée par NTanova. Refuser demande une raison, et se tient loin de Confirmer. --}}
@if ($item->author_id === auth()->id())
    <x-ui.message>Vous avez préparé cette correction : une autre personne de l’école doit y répondre.</x-ui.message>
@elseif (! $autorise)
    <x-ui.message>Ce renseignement est commun à tous les sites de votre école : la direction de l’établissement doit y répondre.</x-ui.message>
@else
    <details class="reponse-refus" @if (old('demande') === $item->id && old('geste') === 'refuser') open @endif>
        <summary>Refuser</summary>
        <form method="post" action="{{ $action }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <label for="refus-{{ $item->id }}">Pourquoi refusez-vous ? NTanova lira votre raison (obligatoire)</label>
            <textarea id="refus-{{ $item->id }}" name="message" rows="3" maxlength="500" required>{{ old('demande') === $item->id && old('geste') === 'refuser' ? old('message') : '' }}</textarea>
            @if (old('demande') === $item->id && old('geste') === 'refuser')<x-erreur champ="message" viser/>@endif
            <button name="geste" value="refuser">Refuser cette correction</button>
        </form>
    </details>
@endif
