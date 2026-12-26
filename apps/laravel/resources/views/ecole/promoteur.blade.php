<x-mise-en-page :titre="$ecole->name" :ecole="$ecole">
    <p class="contexte">Promoteur vérifié · {{ $titre->campus?->displayName() ?? 'Tout l’établissement' }}</p>
    <x-changer-ecole :ecole="$ecole"/>
    <h2>Direction</h2>
    <p>Vous pouvez désigner la direction de l’école. Chaque titulaire accepte sur son compte.</p>
    <x-directions :ecole="$ecole" :portees="$portees" :titre="$titre"/>
</x-mise-en-page>
