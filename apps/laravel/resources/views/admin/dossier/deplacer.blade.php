@use('App\Support\Demandes\Place')
{{-- Le vrai geste, seulement quand rien ne bloque. La page suivante redit tout avant de confirmer. --}}
@if ($peutDeplacer)
    @php($repris = old('formulaire') === 'deplacer')
    <form method="post" action="{{ $ici->sur(route('admin.catalogue.deplacer', $site)) }}" @if ($repris) id="saisie" data-non-envoye @endif>
        @csrf
        <input type="hidden" name="formulaire" value="deplacer">
        <input type="hidden" name="ecole" value="{{ $arrivee->id }}">
        <input type="hidden" name="version" value="{{ $site->page_version }}">
        <x-erreur champ="deplacement" viser/>
        <x-ui.champ nom="motif" id="motif-deplacer" libelle="Pourquoi ce lieu est à l’autre école" aide="Reste dans l’administration." lignes="2" minlength="3" maxlength="500" required :fautif="$repris">{{ $repris ? old('motif') : '' }}</x-ui.champ>
        <x-ui.bouton second>Relire avant de déplacer</x-ui.bouton>
    </form>
@else
    <p class="indication">Pour déplacer ce lieu, il faut aussi le droit de publier.</p>
@endif
