<x-mise-en-page titre="Plus">
    <h2>Gestion</h2>
    <div class="places">
        @foreach ($gestion as $place)
            <x-ui.place :href="$place['url']" :nom="$place['nom']" :detail="$place['detail']" :icone="$place['icone']"/>
        @endforeach
    </div>
    <h2>Et aussi</h2>
    <div class="places">
        <x-ui.place :href="route('mon-compte')" nom="Mon compte" detail="Ton profil et ta connexion" icone="compte"/>
        <x-ui.place :href="route('accueil')" nom="Voir le site public" detail="La page que voient les familles" icone="oeil"/>
        <x-ui.place :href="route('admin.blocs')" nom="Les blocs des écrans" detail="Les boutons, les états et les listes, avec des exemples inventés" icone="liste"/>
    </div>
    <x-ui.sortie/>
</x-mise-en-page>
