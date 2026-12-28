@use('App\Support\ServicesScolaires')
<x-mise-en-page titre="Mes demandes">
    <p class="indication">Ouvrez une demande pour la commencer ou pour suivre sa réponse.</p>
    <div class="places">
        @if (ServicesScolaires::actif())
            <x-ui.place :href="route('scolarite.demandes')" nom="Rejoindre une école" detail="Relier votre compte à une inscription existante"/>
        @endif
        @if (ServicesScolaires::actif('famille'))
            <x-ui.place :href="route('famille.demandes')" nom="Suivre un enfant" detail="Vos demandes de représentant"/>
        @endif
        @if ($enseigne)
            <x-ui.place :href="route('enseignement.index')" nom="Mes cours" detail="Accepter, refuser ou rendre un cours"/>
        @endif
        @if (ServicesScolaires::actif('archives'))
            <x-ui.place :href="route('archives.suivi')" nom="Corrections de mes archives" detail="Les erreurs signalées à une ancienne école"/>
        @endif
        <x-ui.place :href="route('representation.index')" nom="Représenter une école" detail="Vous dirigez une école ou vous en êtes promoteur"/>
        <x-ui.place :href="route('signalements.index')" nom="Signaler une école absente" detail="Elle existe, mais elle n’est pas dans l’annuaire"/>
        @unless ($relais)
            <x-ui.place :href="route('candidature.index')" nom="Devenir relais" detail="Proposer votre candidature ou la suivre"/>
        @endunless
    </div>
    @if ($demarches->isNotEmpty())
        <h2 id="suivi">Suivi de mes démarches actives et passées</h2>
        <ul>
            @foreach ($demarches as $demarche)<x-demarche :$demarche/>@endforeach
        </ul>
    @endif
</x-mise-en-page>
