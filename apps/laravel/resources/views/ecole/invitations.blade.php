<x-mise-en-page titre="Inviter un gestionnaire de page">
    <x-contexte :mandat="$mandat"/>

    <x-erreur champ="invitation" />

    <h2>Inviter</h2>
    <p>Un gestionnaire de page propose des corrections de la page d’un site. Il ne peut inviter personne.</p>
    <form method="POST" action="{{ route('ecole.invitations.store', ['mandat' => $mandat->id]) }}">
        @csrf
        <label for="email">Adresse e-mail de la personne</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="254">
        <x-erreur champ="email" />

        <label for="campus_id">Site</label>
        <select id="campus_id" name="campus_id" required>
            @foreach ($sites as $site)
                <option value="{{ $site->id }}" @selected(old('campus_id') === $site->id)>{{ $site->institution->name }} · {{ $site->displayName() }}</option>
            @endforeach
        </select>
        <x-erreur champ="campus_id" />

        <button type="submit">Envoyer l’invitation</button>
    </form>

    <h2>Invitations</h2>
    @forelse ($invitations as $invitation)
        @if ($loop->first)<ul>@endif
        <x-invitation :invitation="$invitation"
            :annuler="route('ecole.invitations.annuler', [$invitation, 'mandat' => $mandat->id])"
            :renvoyer="route('ecole.invitations.renvoyer', [$invitation, 'mandat' => $mandat->id])" />
        @if ($loop->last)</ul>@endif
    @empty
        <p>Aucune invitation.</p>
    @endforelse
</x-mise-en-page>
