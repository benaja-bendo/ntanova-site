<x-mise-en-page :titre="$ecole->name" :ecole="$ecole">
    @if ($plusieursEcoles)
        <a class="lien-compte" href="{{ config('espaces.hotes') ? route('ecole.entree') : route('mon-compte') }}">Changer d’établissement</a>
    @endif
    <h2>Choisir une fonction</h2>
    @foreach ($fonctions as $fonction)
        <x-ui.ligne href="{{ $fonction['url'] }}"><strong>{{ $fonction['nom'] }}</strong><span>{{ $fonction['detail'] }}</span></x-ui.ligne>
    @endforeach
</x-mise-en-page>
