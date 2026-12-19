@props(['ecole'])
@inject('acces', 'App\Actions\Ecoles\AccesEcoles')
@php
    $groupes = $acces->fonctions(auth()->user());
    $plusieurs = $groupes->get($ecole->id)?->count() > 1;
@endphp
@if($plusieurs || $groupes->count() > 1)
    <nav aria-label="Changer d’espace">
        @if($plusieurs)<a href="{{ route('ecole.choisir',$ecole) }}">Changer de fonction</a>@endif
        @if($groupes->count() > 1)<a href="{{ config('espaces.hotes') ? route('ecole.entree') : route('mon-compte') }}">Changer d’établissement</a>@endif
    </nav>
@endif
