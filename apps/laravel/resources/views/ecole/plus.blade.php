@use('App\Enums\RubriquePublique')
@use('App\Support\AdressesEcole')
<x-mise-en-page titre="Plus" :mandat="$mandat">
    <x-contexte :mandat="$mandat"/>
    @if ($page || $accords->isNotEmpty())
        <h2>Page publique</h2>
        @if ($page && $plusieursSites)<p class="indication">{{ $page->displayName() }}. Les autres sites s’ouvrent depuis l’accueil.</p>@endif
        <div class="places">
            @if ($page)
                <x-ui.place :href="AdressesEcole::apercuFamille($page, $mandat)" nom="Aperçu famille" detail="Votre page telle que les familles la voient" icone="oeil"/>
                <x-ui.place :href="AdressesEcole::formations($page, $mandat)" nom="Formations" detail="Les cours et les groupes proposés" icone="liste"/>
                @if ($directeur)
                    <x-ui.place :href="AdressesEcole::confirmer($page, $mandat)" nom="Confirmer la page" detail="Dire que les informations sont toujours justes" icone="coche"/>
                @endif
                <x-ui.place :href="AdressesEcole::historique($page, $mandat)" nom="Historique" detail="Ce qui a été demandé, publié ou refusé" icone="horloge"/>
            @endif
            @foreach ($accords as $section => $sites)
                @foreach ($sites as $site)
                    <x-ui.place :href="AdressesEcole::accords($site, RubriquePublique::from($section), $mandat)" :nom="RubriquePublique::from($section)->titre()" :detail="$sites->count() > 1 ? $site->displayName($sites) : 'Autoriser ou retirer'" icone="acces"/>
                @endforeach
            @endforeach
        </div>
    @endif
    @if ($directeur)
        <h2>Équipe</h2>
        <div class="places">
            <x-ui.place :href="AdressesEcole::fonctions($mandat)" nom="Accès sur mesure" detail="Quand les choix de l’invitation ne conviennent pas" icone="equipe"/>
            <x-ui.place :href="AdressesEcole::invitations($mandat)" nom="Inviter une personne" detail="Pour tenir la page ou répondre aux parents" icone="partager"/>
            <x-ui.place :href="AdressesEcole::difficultes($mandat)" nom="Difficultés d’accès" detail="Les personnes de votre école qui demandent de l’aide" icone="message"/>
        </div>
    @endif
    @if ($dossiers->isNotEmpty() || $archives->isNotEmpty() || $affectations->isNotEmpty())
        <h2>Outils privés</h2>
        <div class="places">
            @foreach (['Dossiers et inscriptions' => [$dossiers, 'scolarite.gestion'], 'Accès aux archives' => [$archives, 'archives.gestion'], 'Affectations des professeurs' => [$affectations, 'enseignement.equipe']] as $nom => [$sites, $route])
                @foreach ($sites as $site)
                    <x-ui.place :href="route($route, [$mandat, $site])" :nom="$nom" :detail="($sites->count() > 1 ? $site->displayName($sites).' · ' : '').'Essai fictif'"/>
                @endforeach
            @endforeach
        </div>
    @endif
    <h2>Et aussi</h2>
    <div class="places">
        <x-ui.place :href="route('mon-compte.espaces')" nom="Mes espaces" detail="Changer d’école ou d’accès" icone="ecole"/>
        <x-ui.place :href="route('mon-compte')" nom="Mon compte" detail="Votre profil et votre connexion" icone="compte"/>
        @if ($page)<x-ui.place :href="$page->adressePublique().'/'" nom="Voir la page en ligne" :detail="'nº '.$page->public_number" icone="oeil"/>@endif
    </div>
    <x-ui.sortie/>
</x-mise-en-page>
