@use('App\Support\Demandes\Place')
@use('App\Actions\Acces\ChercherPersonnes')
@use('App\Enums\Role')
@use('App\Support\Enseignement')
<x-mise-en-page titre="Personnes" :retour="Place::versATraiter()">
    <p class="indication">Une personne, et tous ses accès sur une page.</p>
    @if ($perdue)<x-ui.message>Cette recherche a expiré. Recommence-la.</x-ui.message>@endif

    <search>
        <form method="post" action="{{ route('admin.utilisateurs.chercher') }}" aria-label="Chercher une personne" data-sans-garde>
            @csrf
            @if ($filtre)<input type="hidden" name="role" value="{{ $filtre }}">@endif
            <x-ui.champ nom="recherche" libelle="Nom, adresse e-mail ou école" type="search" maxlength="120" autocomplete="off" :value="$recherche"/>
            <x-ui.bouton data-patience="Recherche…">Chercher</x-ui.bouton>
        </form>
    </search>
    <x-ui.filtres :choix="ChercherPersonnes::FILTRES" :actif="$filtre" nom="Filtrer les personnes" tout="Tout le monde"
        :adresses="collect(['tout' => null])->union(ChercherPersonnes::FILTRES)->map(fn ($nom, $cle) => route('admin.utilisateurs.index', array_filter(['role' => $cle === 'tout' ? null : $cle, 'liste' => $liste])))->all()"/>

    @if ($signalements->isNotEmpty())
        <h2>Messages signalés par les écoles</h2>
        <ul class="lignes-relais">
            @foreach ($signalements as $un)
                <li>
                    <a href="{{ route('admin.utilisateurs.voir', $un->user_id) }}">
                        <span><strong>{{ $un->auteur?->name ?? 'Compte' }}</strong>
                            <span class="indication">{{ Enseignement::date($un->abuse_reported_at) }} · {{ $un->destination }}<br>{{ $un->abuse_reason }}</span></span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    <h2>{{ Enseignement::nombre($personnes->total(), 'personne', 'personnes') }}</h2>
    @if ($recherche !== '')<p class="indication">Pour « {{ $recherche }} » · <a href="{{ route('admin.utilisateurs.index', array_filter(['role' => $filtre])) }}">Effacer</a></p>@endif
    @if ($personnes->isEmpty())
        <x-ui.vide>Personne ne correspond. Essaie une partie du nom, ou l’adresse e-mail.</x-ui.vide>
    @else
        <ul class="lignes-relais">
            @foreach ($personnes as $un)
                @php
                    $equipe = $un->roles->map(fn ($role) => Role::tryFrom($role->name))->filter();
                    $acces = [
                        ...$un->schoolMemberships->take(2)->map(fn ($m) => $m->libelle().' · '.($m->campus ? ($m->institution?->name ?? 'École').' · '.$m->campus->nomEtVille() : ($m->institution?->nomEtLieux() ?? 'École').' · toute l’école').($m->etatLisible() === 'Actif' ? '' : ' ('.mb_strtolower($m->etatLisible()).')')),
                        ...($un->schoolMemberships->count() > 2 ? ['et '.($un->schoolMemberships->count() - 2).' de plus'] : []),
                        ...($un->promoteur ? ['Promoteur'] : []),
                        ...($equipe->contains(Role::Relais) ? ['Relais'] : []),
                        ...$equipe->reject(fn ($role) => $role === Role::Relais)->map(fn ($role) => 'NTanova · '.$role->libelle()),
                    ];
                @endphp
                <li>
                    <a href="{{ route('admin.utilisateurs.voir', array_filter(['compte' => $un->id, 'liste' => $liste])) }}">
                        <span><strong>{{ $un->name }}</strong>
                            <span class="indication">{{ $un->email }}<br>@forelse ($acces as $ligne){{ $ligne }}@unless ($loop->last)<br>@endunless @empty Aucun accès @endforelse</span>
                            @if ($un->dialogue_blocked_at)<x-ui.etat ton="urgent">Messages suspendus</x-ui.etat>@elseif ($un->abus)<x-ui.etat ton="attente">{{ Enseignement::nombre($un->abus, 'message signalé', 'messages signalés') }}</x-ui.etat>@endif
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
        {{ $personnes->links() }}
    @endif
</x-mise-en-page>
