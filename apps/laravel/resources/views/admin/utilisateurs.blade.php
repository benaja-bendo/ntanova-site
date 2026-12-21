<x-mise-en-page titre="Comptes et utilisateurs">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a> · <a href="{{ route('admin.roles') }}">Gérer les accès internes</a></p>

    @if ($signalementsRecents->isNotEmpty())
        <h2>Abus messagerie signalés récemment ({{ $signalementsRecents->count() }})</h2>
        @foreach ($signalementsRecents as $sig)
            <article class="dossier">
                <p>
                    <strong>{{ $sig->auteur?->name ?? 'Compte' }}</strong> ({{ $sig->auteur?->email }}) ·
                    <span class="pastille-etat pastille-urgent">Signalé le {{ $sig->abuse_reported_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }}</span>
                    @if ($sig->auteur?->dialogue_blocked_at)
                        <span class="pastille-etat pastille-urgent">Messagerie suspendue</span>
                    @endif
                </p>
                <p class="indication">École : {{ $sig->destination }} · Motif : {{ $sig->abuse_reason }}</p>
            </article>
        @endforeach
    @endif

    <search>
        <form method="get" action="{{ route('admin.utilisateurs.index') }}" aria-label="Filtrer les comptes">
            <label for="u-q">Rechercher (nom ou adresse)</label>
            <input id="u-q" type="search" name="recherche" value="{{ $recherche }}">
            <label for="u-role">Rôle ou état</label>
            <select id="u-role" name="role">
                <option value="">Tous les comptes</option>
                <option value="ecole" @selected($role === 'ecole')>Mandat d’école actif</option>
                <option value="abus" @selected($role === 'abus')>Abus messagerie / bloqués</option>
                @foreach ($rolesConnus as $nomRole)
                    <option value="{{ $nomRole }}" @selected($role === $nomRole)>{{ $nomRole }}</option>
                @endforeach
            </select>
            <button type="submit">Filtrer</button>
        </form>
    </search>

    <h2>Comptes ({{ $comptes->total() }})</h2>
    @forelse ($comptes as $compte)
        <article class="dossier">
            <p>
                <strong>{{ $compte->name }}</strong> · {{ $compte->email }}
                @if ($compte->two_factor_confirmed_at)<span class="pastille-etat pastille-publie">2FA actif</span>@endif
                @if ($compte->dialogue_blocked_at)<span class="pastille-etat pastille-urgent">Messagerie suspendue</span>@endif
                @if (($compte->abus_dialogue_count ?? 0) > 0)<span class="pastille-etat pastille-attente">{{ $compte->abus_dialogue_count }} signalement(s)</span>@endif
            </p>
            @if ($compte->dialogue_blocked_at && $compte->dialogue_blocked_reason)
                <p class="indication">Motif de suspension messagerie : {{ $compte->dialogue_blocked_reason }}</p>
            @endif
            @if ($compte->roles->isNotEmpty())
                <p class="indication">Rôles internes : {{ $compte->roles->pluck('name')->implode(', ') }}</p>
            @endif
            @if ($compte->schoolMemberships->isNotEmpty())
                <p class="indication">
                    Mandats école :
                    {{ $compte->schoolMemberships->map(fn ($m): string => ($m->institution?->name ?? 'École').' ('.$m->role->value.($m->campus ? ' · '.$m->campus->displayName() : '').')')->implode(' ; ') }}
                </p>
            @endif
            @if ($compte->id !== auth()->id())
                <details>
                    <summary>{{ $compte->dialogue_blocked_at ? 'Rétablir la messagerie' : 'Suspendre l’envoi de messages (anti-abus)' }}</summary>
                    <form method="post" action="{{ route('admin.utilisateurs.dialogue', $compte) }}">
                        @csrf
                        @if ($compte->dialogue_blocked_at)
                            <input type="hidden" name="geste" value="retablir">
                            <button type="submit">Rétablir l’envoi de messages</button>
                        @else
                            <input type="hidden" name="geste" value="bloquer">
                            <label>Motif de suspension (obligatoire)
                                <input type="text" name="motif" minlength="3" maxlength="240" required>
                            </label>
                            <button type="submit" value="retirer">Suspendre la messagerie</button>
                        @endif
                    </form>
                </details>
            @endif
        </article>
    @empty
        <p>Aucun compte trouvé.</p>
    @endforelse
    {{ $comptes->links() }}
</x-mise-en-page>
