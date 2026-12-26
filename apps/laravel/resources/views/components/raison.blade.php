@props(['phrase', 'ecole' => null, 'place' => null])
@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Support\Demandes\Place')
{{-- Pourquoi rien n'avance. Quand c'est un désaccord sur qui dirige l'école, la phrase dit aussi où le régler, ou qui s'en occupe. --}}
{{ $phrase }}
@if ($ecole && DesaccordOuvert::estLaRaison($phrase))
    @if (auth()->user()?->peutEnInterne('acces'))
        @php($adresse = route('admin.gouvernance.voir', $ecole))
        <a class="lien-compte" href="{{ $place ? $place->sur($adresse) : Place::garder($adresse) }}">Régler le désaccord</a>
    @else
        La personne qui gère les accès doit s’en occuper.
    @endif
@endif
