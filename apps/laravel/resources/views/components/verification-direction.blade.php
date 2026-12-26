@props(['id', 'promoteur' => false, 'mode' => 'absence', 'repris' => false])
@use('App\Support\DatesScolaires')
{{-- La décision ou la vérification qui fonde un rôle de direction. « repris » : ce formulaire vient d'être refusé, sa saisie revient. --}}
@php($sources = ['ecrit' => 'Écrit', 'sur_place' => 'Rencontre sur place', 'appel' => 'Appel à un numéro déjà connu'])
<x-canal-verification :id="$id" :choix="$sources" :libelle="$promoteur ? 'Forme de la décision' : 'Comment as-tu vérifié ?'" :repris="$repris"/>
<x-ui.champ nom="date" :id="'date-'.$id" :libelle="$promoteur ? 'Date de la décision' : 'Jour de la vérification'" type="date" required :max="DatesScolaires::aujourdhui()" :fautif="$repris" :value="$repris ? old('date') : ''"/>
<x-ui.champ nom="note" :id="'note-'.$id" :libelle="$promoteur ? 'Motif, lu seulement par NTanova' : 'Qui a confirmé, et comment'" aide="Jamais de pièce d’identité." :lignes="2" minlength="3" maxlength="300" required :fautif="$repris">{{ $repris ? old('note') : '' }}</x-ui.champ>
@if ($mode === 'public' || $mode === 'collectif')
    <label><input type="checkbox" name="accord" value="{{ $mode }}" required @checked($repris && old('accord') === $mode)>
        {{ $mode === 'public' ? 'J’ai vérifié la décision de l’autorité compétente.' : 'J’ai vérifié l’accord de tous les promoteurs concernés.' }}</label>
@endif
<label><input name="confirmation" type="checkbox" required value="1" @checked($repris && old('confirmation'))>
    {{ $promoteur ? 'Je confirme cette désignation et sa date d’effet.' : 'J’ai vérifié cette responsabilité sans passer par la personne concernée.' }}</label>
