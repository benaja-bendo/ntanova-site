<x-mise-en-page :titre="$mandat->institution->name" :ecole="$mandat->institution">
    <x-contexte :mandat="$mandat" :nom="false"/>

    @if ($sites->isNotEmpty())
        <h2>Ma page publique</h2>
        <p class="indication">Toutes les informations affichées aux familles se mettent à jour ici, site par site.</p>
        @foreach ($sites as $site)
            <article class="carte-ecole-hub">
                <h3>{{ $site->displayName() }} @if ($site->public_number)<span class="pastille-etat pastille-publie">nº {{ $site->public_number }}</span>@endif</h3>
                @if ($site->city || $site->district)
                    <p class="indication mt-0">{{ implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood])) }}</p>
                @endif
                @if ($site->public_number && $site->publication === \App\Enums\Publication::Publiee && $sitesFormations->contains($site->id))
                    <div class="ma-page-barre">
                        <a class="action" href="{{ route('ecole.ma-page', [$mandat, $site]) }}" aria-label="Gérer ma page · {{ $site->displayName() }}">Gérer ma page</a>
                        <a class="action-secondaire" href="{{ route('ecole.ma-page.apercu', [$mandat, $site]) }}" aria-label="Aperçu famille · {{ $site->displayName() }}">Aperçu famille</a>
                        @if ($mandat->role === \App\Enums\RoleEcole::Directeur)
                            <a class="action-secondaire" href="{{ route('accords.confirmer', [$mandat, $site]) }}">Confirmer la fiche</a>
                        @endif
                    </div>
                    <p class="indication">
                        Accès directs :
                        <a href="{{ route('ecole.formations.site', [$mandat, $site]) }}">Formations</a> ·
                        <a href="{{ route('ecole.rubriques.site', [$mandat, $site, 'photos']) }}">Photos</a> ·
                        <a href="{{ route('ecole.rubriques.site', [$mandat, $site, 'admissions']) }}">Admissions</a>
                    </p>
                @else
                    <a class="choix" href="{{ route('horaires.fiche', [$mandat, $site]) }}">
                        <strong>{{ $site->displayName() }}</strong>
                        <span>Horaires et suivi des propositions</span>
                    </a>
                @endif
            </article>
        @endforeach
    @else
        <p>Aucune page à gérer avec cette fonction.</p>
    @endif

    @if (($peutQuestions ?? false) || $mandat->role === \App\Enums\RoleEcole::Directeur)
        <h2>Échanges et équipe</h2>
        @if ($peutQuestions ?? false)
            <a class="choix" href="{{ route('ecole.dialogue.index', $mandat) }}">
                <strong>Questions des visiteurs</strong>
                <span>{{ $questions ? $questions.' à traiter' : 'Aucune question en attente' }}</span>
            </a>
        @endif
        @if ($mandat->role === \App\Enums\RoleEcole::Directeur)
            <a class="choix" href="{{ route('equipe.index', $mandat) }}"><strong>Gérer l’équipe</strong><span>Mandats actifs et révocations</span></a>
            <a class="choix" href="{{ route('fonctions.index', $mandat) }}"><strong>Adapter les fonctions</strong><span>Permissions par rôle dans votre établissement</span></a>
            <a class="choix" href="{{ route('ecole.invitations.index', ['mandat' => $mandat->id]) }}"><strong>Inviter un gestionnaire de page</strong><span>Délégation nominative datée</span></a>
            <p><a href="{{ route('aide.direction.index', $mandat) }}">Difficultés transmises à la direction</a></p>
        @endif
    @endif

    @if ($sitesScolaires->isNotEmpty() || $sitesArchives->isNotEmpty())
        <h2>Outils privés</h2>
        @foreach ($sitesScolaires as $site)
            <a class="choix" href="{{ route('scolarite.gestion', [$mandat, $site]) }}"><strong>Dossiers et inscriptions</strong><span>{{ $site->displayName() }} · Essai fictif</span></a>
        @endforeach
        @foreach ($sitesArchives as $site)
            <a class="choix" href="{{ route('archives.gestion', [$mandat, $site]) }}"><strong>Accès aux archives</strong><span>{{ $site->displayName() }} · Essai fictif</span></a>
        @endforeach
    @endif

    @foreach ($accords as $bloc)
        @if ($bloc['sites']->isNotEmpty())
            <h2>{{ $bloc['rubrique']->titre() }}</h2>
            @foreach ($bloc['sites'] as $site)
                <a class="choix" href="{{ route('accords.index', [$mandat, $site, $bloc['rubrique']]) }}">{{ $site->displayName() }} · {{ $bloc['rubrique']->titre() }}</a>
            @endforeach
        @endif
    @endforeach
</x-mise-en-page>
