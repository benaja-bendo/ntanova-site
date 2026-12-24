@props(['item', 'partout' => false])
<x-ui.bloc aria-labelledby="titre-enligne">
    <h2 id="titre-enligne">Aujourd’hui en ligne</h2>
    <x-version-accord :item="$item"/>
    <x-retirer-accord :item="$item" :partout="$partout"/>
</x-ui.bloc>
