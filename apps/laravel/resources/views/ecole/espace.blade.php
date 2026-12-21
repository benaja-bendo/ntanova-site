<x-mise-en-page :titre="$mandat->institution->name" :ecole="$mandat->institution">
    <x-contexte :mandat="$mandat" :nom="false"/>
    @if ($mandat->role === \App\Enums\RoleEcole::Directeur)
        <a class="choix" href="{{ route('ecole.dialogue.index', $mandat) }}">
            <strong>Questions des visiteurs</strong>
            <span>{{ $questions ? $questions.' à traiter' : 'Aucune question en attente' }}</span>
        </a>
        <h2>Équipe</h2>
        <p><a href="{{ route('aide.direction.index',$mandat) }}">Difficultés transmises à la direction</a></p>
        <a class="choix" href="{{ route('equipe.index',$mandat) }}">Gérer l’équipe</a>
        <a class="choix" href="{{ route('fonctions.index', $mandat) }}">Adapter les fonctions</a>
        <a class="choix" href="{{ route('ecole.invitations.index', ['mandat' => $mandat->id]) }}">Inviter un gestionnaire de page</a>
    @endif
    @foreach ($sitesScolaires as $site)
        <a class="choix" href="{{ route('scolarite.gestion',[$mandat,$site]) }}"><strong>Dossiers et inscriptions</strong><span>{{ $site->displayName() }} · Essai fictif</span></a>
    @endforeach
    @foreach ($sitesArchives as $site)
        <a class="choix" href="{{ route('archives.gestion',[$mandat,$site]) }}"><strong>Accès aux archives</strong><span>{{ $site->displayName() }} · Essai fictif</span></a>
    @endforeach
    @if ($sites->isNotEmpty())
        <h2>Pages de l’établissement</h2>
        @foreach ($sites as $site)
            <a class="choix" href="{{ route('horaires.fiche', [$mandat, $site]) }}"><strong>{{ $site->displayName() }}</strong><span>Horaires et suivi des propositions</span></a>
            @if ($site->public_number && $site->publication === \App\Enums\Publication::Publiee && $sitesFormations->contains($site->id))
                <a class="choix" href="{{ route('ecole.formations.site',[$mandat,$site]) }}"><strong>Formations et groupes de cours</strong><span>{{ $site->label ?: $site->city }} · nº {{ $site->public_number }}</span></a>
                <a class="choix" href="{{ route('ecole.rubriques.site',[$mandat,$site,'photos']) }}"><strong>Photos, admissions, agréments et actualités</strong><span>{{ $site->label ?: $site->city }} · nº {{ $site->public_number }}</span></a>
            @endif
            @if ($mandat->role === \App\Enums\RoleEcole::Directeur && $site->public_number && $site->publication === \App\Enums\Publication::Publiee)
                <p><a href="{{ route('accords.confirmer',[$mandat,$site]) }}">Confirmer la fiche de {{ $site->displayName() }}</a></p>
            @endif
        @endforeach
    @else
        <p>Aucune page à gérer avec cette fonction.</p>
    @endif
    @foreach ($accords as $bloc)
        @if ($bloc['sites']->isNotEmpty())
            <h2>{{ $bloc['rubrique']->titre() }}</h2>
            @foreach ($bloc['sites'] as $site)
                <a class="choix" href="{{ route('accords.index',[$mandat,$site,$bloc['rubrique']]) }}">{{ $site->displayName() }} · {{ $bloc['rubrique']->titre() }}</a>
            @endforeach
        @endif
    @endforeach
</x-mise-en-page>
