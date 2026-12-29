<x-mise-en-page titre="Plus">
    <div class="places">
        <x-ui.place :href="route('mon-compte.profil')" nom="Profil et sécurité" detail="Nom, e-mail, mot de passe et double vérification" icone="acces"/>
        <x-ui.place :href="route('aide.index')" nom="Aide" detail="Retrouver un accès ou fermer mon compte" icone="message"/>
        <x-ui.place :href="route('accueil')" nom="Voir le site public" detail="Chercher une école ou une formation" icone="oeil"/>
        <x-ui.place :href="route('contact')" nom="Contacter NTanova" icone="telephone"/>
    </div>
    <p><a href="{{ route('confidentialite') }}">Confidentialité</a> · <a href="{{ route('mentions-legales') }}">Mentions légales</a></p>
    <x-ui.sortie/>
</x-mise-en-page>
