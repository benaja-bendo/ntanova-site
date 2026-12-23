<x-mise-en-page titre="Administration">
    <p class="indication">Indicateurs calculés le {{ $pilotage['calcule_a'] }}, filtrés selon vos permissions. Aucun contenu privé d’échange école-famille n’est lu pour produire ces chiffres.</p>

    <section aria-label="Files de travail prioritaires">
        <h2>Pilotage et files actives</h2>
        @foreach ($pilotage['blocs'] as $bloc)
            <article class="dossier" data-indicateur="{{ $bloc['cle'] }}">
                <h3>{{ $bloc['titre'] }} — <strong>{{ $bloc['total'] }}</strong> {{ $bloc['unite'] }}</h3>
                <p class="indication">{{ $bloc['definition'] }}</p>
                @if ($bloc['details'] !== [])
                    <ul>
                        @foreach ($bloc['details'] as $detail)
                            <li>
                                {{ $detail['libelle'] }} : <strong>{{ $detail['valeur'] }}</strong>
                                @if ($detail['lien']) · <a href="{{ $detail['lien'] }}">Ouvrir</a>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                <p><a href="{{ $bloc['lien'] }}">{{ $bloc['lien_libelle'] }}</a></p>
            </article>
        @endforeach
    </section>

    <h2>Toutes les destinations autorisées</h2>
    <nav aria-label="Actions autorisées">
        @if ($relecture || $publication)
            <p><a href="{{ route('admin.formations.index') }}">Formations et groupes de cours</a></p>
            <p><a href="{{ route('admin.rubriques.index') }}">Photos, admissions, agréments et actualités</a></p>
            <p><a href="{{ route('admin.historique') }}">Historique des décisions et des mises en ligne</a></p>
        @endif
        @if (auth()->user()->roles()->whereIn('name', ['administrateur', 'fondateur'])->where('guard_name', 'web')->exists() && Route::has('admin.messages.index'))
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
        <p><a href="{{ route('admin.trafic.index') }}">Trafic public (sans cookie — un clic ne prouve aucun appel ni inscription)</a></p>
        <p><a href="{{ route('mon-compte') }}">Mon compte</a></p>
    </nav>
</x-mise-en-page>
