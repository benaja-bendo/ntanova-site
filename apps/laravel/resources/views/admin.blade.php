<x-mise-en-page titre="Administration">
    <nav aria-label="Actions autorisées">
        @if ($relecture || $publication)
            <p><a href="{{ route('admin.formations.index') }}">Formations et groupes de cours</a></p>
            <p><a href="{{ route('admin.rubriques.index') }}">Photos, admissions, agréments et actualités</a></p>
        @endif
        @if (auth()->user()->hasRole('administrateur') && Route::has('admin.messages.index'))
            <p><a href="{{ route('admin.messages.index') }}">Messages reçus</a></p>
        @endif
        @if ($relecture)
            <p><a href="{{ route('admin.relecture') }}">Relire les horaires</a></p>
        @endif
        @if ($decision)
            <p><a href="{{ route('admin.signalements.index') }}">Identifier les écoles (file terrain)</a></p>
            <p><a href="{{ route('admin.catalogue.index') }}">Catalogue des écoles et création</a></p>
            <p><a href="{{ route('admin.missions.index') }}">Missions des relais</a></p>
            <p><a href="{{ route('admin.paie.index') }}">Paie et soldes des relais</a></p>
        @endif
        @if ($publication)
            <p><a href="{{ route('admin.publication.index') }}">Publication des fiches</a></p>
        @endif
        @if ($decision || $publication)
            <p><a href="{{ route('admin.accords') }}">Accords de publication</a></p>
        @endif
        @if ($assistance)
            <p><a href="{{ route('aide.assistance.index') }}">Assistance aux comptes</a></p>
        @endif
        @if ($acces)
            <p><a href="{{ route('aide.acces.index') }}">Difficultés transmises par l’assistance</a></p>
            <p><a href="{{ route('admin.relais') }}">Candidatures des relais</a></p>
            <p><a href="{{ route('admin.gouvernance.index') }}">Directions et promoteurs</a></p>
            <p><a href="{{ route('admin.representation.index') }}">Vérifier la représentation</a></p>
            <p><a href="{{ route('admin.roles') }}">Accès de l’équipe NTanova</a></p>
            <p><a href="{{ route('admin.utilisateurs.index') }}">Comptes et utilisateurs</a></p>
            <p><a href="{{ route('admin.invitations.index') }}">Invitations des écoles</a></p>
        @endif
        <p><a href="{{ route('admin.trafic.index') }}">Trafic public (sans cookie)</a></p>
        <p><a href="{{ route('mon-compte') }}">Mon compte</a></p>
    </nav>
</x-mise-en-page>
