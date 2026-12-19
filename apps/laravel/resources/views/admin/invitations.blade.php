<x-mise-en-page titre="Invitations d’école">
    <p><a href="{{ route('admin') }}">Administration</a></p>

    <x-erreur champ="invitation" />

    <h2>Inviter</h2>
    <p>Vérifiez d’abord la désignation auprès de l’école. Quand une direction existe, elle seule invite son équipe. En son absence, vérifiez le premier gestionnaire par appel indépendant ou sur place. Ne joignez aucun justificatif.</p>
    <form method="POST" action="{{ route('admin.invitations.store') }}">
        @csrf
        <label for="email">Adresse e-mail de la personne</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="254">
        <x-erreur champ="email" />

        <label for="institution_id">Établissement</label>
        <select id="institution_id" name="institution_id" required>
            @foreach ($etablissements as $etablissement)
                <option value="{{ $etablissement->id }}" @selected(old('institution_id') === $etablissement->id)>{{ $etablissement->name }}</option>
            @endforeach
        </select>
        <x-erreur champ="institution_id" />

        <label for="campus_id">Site (vide : tout l’établissement, pour un directeur)</label>
        <select id="campus_id" name="campus_id">
            <option value="">—</option>
            @foreach ($etablissements as $etablissement)
                <optgroup label="{{ $etablissement->name }}">
                    @foreach ($etablissement->campuses as $site)
                        <option value="{{ $site->id }}" @selected(old('campus_id') === $site->id)>{{ $site->displayName() }}@if ($site->publication === \App\Enums\Publication::Retiree) · fiche retirée (direction seulement)@endif</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
        <x-erreur champ="campus_id" />

        <label for="role">Rôle</label>
        <select id="role" name="role" required>
            @foreach ($roles as $role)
                <option value="{{ $role->value }}" @selected(old('role') === $role->value)>{{ $role->libelle() }}</option>
            @endforeach
        </select>
        <x-erreur champ="role" />

        <label for="verification_channel">Comment avez-vous vérifié la désignation ?</label>
        <select id="verification_channel" name="verification_channel" required>
            <option value="">—</option>
            @foreach ($canaux as $canal)
                <option value="{{ $canal->value }}" @selected(old('verification_channel') === $canal->value)>{{ $canal->libelle() }}</option>
            @endforeach
        </select>
        <x-erreur champ="verification_channel" />

        <label for="verified_on">Date de la vérification</label>
        <input id="verified_on" type="date" name="verified_on" required value="{{ old('verified_on') }}">
        <x-erreur champ="verified_on" />

        <label for="verification_note">Note (300 caractères au plus, jamais de pièce d’identité)</label>
        <input id="verification_note" type="text" name="verification_note" required value="{{ old('verification_note') }}" maxlength="300">
        <x-erreur champ="verification_note" />

        <button type="submit">Envoyer l’invitation</button>
    </form>

    <h2>Invitations</h2>
    @forelse ($invitations as $invitation)
        @if ($loop->first)<ul>@endif
        <x-invitation :invitation="$invitation" :admin="true"
            :annuler="route('admin.invitations.annuler', $invitation)"
            :renvoyer="route('admin.invitations.renvoyer', $invitation)" />
        @if ($loop->last)</ul>@endif
    @empty
        <p>Aucune invitation.</p>
    @endforelse
</x-mise-en-page>
