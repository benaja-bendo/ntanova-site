@use('App\Support\Demandes\Place')
{{-- Une réponse, un bouton. La faute et le texte gardé ne reviennent que dans le formulaire qui vient d'être envoyé. --}}
@php($sienne = old('geste') === $valeur)
<form method="post" action="{{ Place::garder(route('admin.signalements.decider', $item)) }}">
    @csrf
    <input type="hidden" name="revision" value="{{ $item->revision }}">
    <x-ui.champ nom="message" id="message-{{ $valeur }}" :$libelle :$aide :lignes="3" maxlength="500" required :fautif="$sienne">{{ $sienne ? old('message') : '' }}</x-ui.champ>
    <x-ui.bouton name="geste" :value="$valeur" :second="$valeur !== 'preciser'">{{ $bouton }}</x-ui.bouton>
</form>
