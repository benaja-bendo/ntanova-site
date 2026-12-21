<x-mise-en-page titre="Comptes et utilisateurs">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a> · <a href="{{ route('admin.roles') }}">Gérer les accès internes</a></p>

    <search>
        <form method="get" action="{{ route('admin.utilisateurs.index') }}" aria-label="Filtrer les comptes">
            <label for="u-q">Rechercher (nom ou adresse)</label>
            <input id="u-q" type="search" name="recherche" value="{{ $recherche }}">
            <label for="u-role">Rôle</label>
            <select id="u-role" name="role">
                <option value="">Tous les comptes</option>
                <option value="ecole" @selected($role === 'ecole')>Mandat d’école actif</option>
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
            </p>
            @if ($compte->roles->isNotEmpty())
                <p class="indication">Rôles internes : {{ $compte->roles->pluck('name')->implode(', ') }}</p>
            @endif
            @if ($compte->schoolMemberships->isNotEmpty())
                <p class="indication">
                    Mandats école :
                    {{ $compte->schoolMemberships->map(fn ($m): string => ($m->institution?->name ?? 'École').' ('.$m->role->value.($m->campus ? ' · '.$m->campus->displayName() : '').')')->implode(' ; ') }}
                </p>
            @endif
        </article>
    @empty
        <p>Aucun compte trouvé.</p>
    @endforelse
    {{ $comptes->links() }}
</x-mise-en-page>
