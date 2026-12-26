@use('App\Support\Demandes\Motif')
<form method="post" action="{{ $suivi->action }}">
    @csrf
    <input type="hidden" name="geste" value="{{ $suivi->arreter }}">
    <input type="hidden" name="revision" value="{{ $item->revision }}">
    <x-ui.champ nom="motif" :id="'motif-'.$item->id" :libelle="$suivi->arreter === 'refuser' ? Motif::REFUS : Motif::ACCORD" lignes="3" :fautif="$ecrit !== null" :autofocus="$ecrit !== null" required>{{ $ecrit }}</x-ui.champ>
    <button type="submit" value="refuser">{{ $suivi->arreter === 'refuser' ? 'Refuser' : 'Retirer cet accord' }}</button>
</form>
