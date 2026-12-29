@use('App\Support\ServicesScolaires')
<x-mise-en-page titre="Mes demandes">
    @if ($demarches->isNotEmpty())
        <h2 id="suivi">Suivi des demandes</h2>
        <ul class="co-demarches">
            @foreach ($demarches as $demarche)<x-demarche :$demarche/>@endforeach
        </ul>
        <h2>Nouvelle demande</h2>
    @endif
    <div class="places">
        @if (ServicesScolaires::actif())
            <x-ui.place :href="route('scolarite.demandes')" nom="Rejoindre une école" detail="Retrouver mon inscription en tant qu’élève ou étudiant"/>
        @endif
        @if (ServicesScolaires::actif('famille'))
            <x-ui.place :href="route('famille.demandes')" nom="Suivre la scolarité de mon enfant"/>
        @endif
        @if ($enseigne)
            <x-ui.place :href="route('enseignement.index')" nom="Mes cours" detail="Accepter, refuser ou rendre un cours"/>
        @endif
        @if (ServicesScolaires::actif('archives'))
            <x-ui.place :href="route('archives.suivi')" nom="Corrections de mes archives" detail="Les erreurs signalées à une ancienne école"/>
        @endif
        <x-ui.place :href="route('representation.index')" nom="Représenter une école" detail="Pour la direction ou le promoteur"/>
        <x-ui.place :href="route('signalements.index')" nom="Signaler une école absente"/>
        @unless ($relais)
            <x-ui.place :href="route('candidature.index')" nom="Devenir relais" detail="Déposer ou suivre ma candidature"/>
        @endunless
    </div>
</x-mise-en-page>
