@use('App\Support\Enseignement')
{{-- Revenir en arrière, tant que rien de nouveau n'est arrivé sur ce lieu. --}}
@php($repris = old('formulaire') === 'annuler-deplacement')
<div id="retour-deplacement">
    <h3>Annuler le déplacement</h3>
    <p>Ce lieu était dans « {{ $ecole->name }} » jusqu’au {{ Enseignement::date($le) }}.</p>
    @if ($empechements !== [])
        <ul>@foreach ($empechements as $raison)<li>{{ $raison }}</li>@endforeach</ul>
    @else
        <form method="post" action="{{ $ici->sur(route('admin.catalogue.deplacer.annuler', $site)) }}" @if ($repris) id="saisie" data-non-envoye @endif>
            @csrf
            <input type="hidden" name="formulaire" value="annuler-deplacement">
            <input type="hidden" name="version" value="{{ $site->page_version }}">
            <x-erreur champ="deplacement" viser/>
            <x-ui.champ nom="motif" id="motif-retour" libelle="Pourquoi revenir en arrière" aide="Reste dans l’administration." lignes="2" minlength="3" maxlength="500" required :fautif="$repris">{{ $repris ? old('motif') : '' }}</x-ui.champ>
            <x-ui.bouton second>Relire avant d’annuler</x-ui.bouton>
        </form>
    @endif
</div>
