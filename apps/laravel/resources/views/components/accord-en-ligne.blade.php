@props(['item', 'partout' => false, 'masque' => false])
<x-ui.bloc aria-labelledby="titre-enligne">
    <h2 id="titre-enligne">{{ $masque ? 'Ce numéro n’est plus sur la page' : 'Aujourd’hui en ligne' }}</h2>
    @if ($masque)<p>Il a été masqué tout de suite, à la suite d’un retrait urgent. Voici l’accord que l’école avait donné.</p>@endif
    <x-version-accord :item="$item"/>
    <x-retirer-accord :item="$item" :partout="$partout"/>
</x-ui.bloc>
