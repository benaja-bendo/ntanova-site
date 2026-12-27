@use('App\Support\Enseignement')
{{-- Ressortir la fiche rangée, tant que rien de nouveau n'est arrivé sur celle qui reste. --}}
@php($repris = old('formulaire') === 'annuler-fusion')
<div id="retour-fusion">
    <h3>Annuler la fusion</h3>
    <p>« {{ $nom }} » a été rangée avec cette fiche le {{ Enseignement::date($le) }}.</p>
    @if ($empechements !== [])
        <ul>@foreach ($empechements as $raison)<li>{{ $raison }}</li>@endforeach</ul>
    @else
        <form method="post" action="{{ $ici->sur(route('admin.catalogue.fusionner.annuler', $site)) }}" @if ($repris) id="saisie" data-non-envoye @endif>
            @csrf
            <input type="hidden" name="formulaire" value="annuler-fusion">
            <input type="hidden" name="version" value="{{ $site->page_version }}">
            <x-erreur champ="fusion" viser/>
            <x-ui.champ nom="motif" id="motif-retour-fusion" libelle="Pourquoi séparer de nouveau les deux fiches" aide="Reste dans l’administration." lignes="2" minlength="3" maxlength="500" required :fautif="$repris">{{ $repris ? old('motif') : '' }}</x-ui.champ>
            <x-ui.bouton second>Relire avant d’annuler</x-ui.bouton>
        </form>
    @endif
</div>
