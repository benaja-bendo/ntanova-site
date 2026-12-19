<x-mise-en-page :titre="$ecole->name">
    <p class="contexte">Promoteur vérifié · {{ $titre->campus?->displayName() ?? 'Tout l’établissement' }}</p>
    <p><a href="{{ route('ecole.choisir',$ecole) }}">Changer de fonction</a></p>
    <h2>Direction</h2>
    <p>Cette fonction permet de désigner une direction. Chaque titulaire accepte sur son compte.</p>
    <x-directions :ecole="$ecole" :portees="$portees" :titre="$titre"/>
</x-mise-en-page>
