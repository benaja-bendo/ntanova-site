@use('App\Enums\StatutInvitation')
@use('App\Support\AccesEnPhrases')
@use('App\Support\AdressesEcole')
@php
    $etat = $invitation->effectiveStatus();
    $jour = fn ($date) => $date->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY');
    [$ton, $mot, $quand] = match ($etat) {
        StatutInvitation::EnAttente => ['attente', 'Envoyée', 'Le '.$jour($invitation->created_at).'. Elle peut accepter jusqu’au '.$jour($invitation->expires_at).'.'],
        StatutInvitation::Acceptee => ['publie', 'Acceptée', $invitation->accepted_at ? 'Le '.$jour($invitation->accepted_at).'.' : null],
        StatutInvitation::Expiree => ['incomplet', 'Expirée', 'Sans réponse depuis le '.$jour($invitation->expires_at).'.'],
        StatutInvitation::Annulee => ['incomplet', 'Annulée', $invitation->cancelled_at ? 'Le '.$jour($invitation->cancelled_at).'.' : null],
    };
@endphp
<article class="dossier membre" id="invitation-{{ $invitation->id }}">
    <details class="ligne-invitation" @if ($invitations->count() <= 4 || old('invitation_annulee') === $invitation->id) open @endif>
        <summary>
            <strong>{{ $invitation->destinataire() }}</strong>
            <x-ui.etat :ton="$ton">{{ $mot }}</x-ui.etat>
        </summary>
        @if ($quand)<p>{{ $quand }}</p>@endif
        @if ($invitation->membership?->revoked_at)<p>Accès retiré depuis, le {{ $jour($invitation->membership->revoked_at) }}.</p>
        @else<p>{{ AccesEnPhrases::invitation($invitation) }}</p>@endif
        @if ($invitation->fonction && ! $invitation->fonction->estLeModele())<p class="indication">Accès « {{ $invitation->fonction->name }} »</p>@endif
        @if ($sites->count() > 1)<p class="indication">{{ $invitation->campus?->displayName() }}</p>@endif
        <x-dates-mandat :debut="$invitation->access_starts_at" :fin="$invitation->access_ends_at"/>
        @if ($renvoyables->contains($invitation->id))
            <form method="POST" action="{{ AdressesEcole::invitationsRenvoyer($mandat, $invitation) }}">
                @csrf
                <x-ui.bouton second>Renvoyer</x-ui.bouton>
            </form>
        @endif
        @if ($etat === StatutInvitation::EnAttente)
            <details @if ($errors->has('motif') && old('invitation_annulee') === $invitation->id) open @endif>
                <summary>Annuler cette invitation</summary>
                <form method="POST" action="{{ AdressesEcole::invitationsAnnuler($mandat, $invitation) }}">
                    @csrf
                    <input type="hidden" name="invitation_annulee" value="{{ $invitation->id }}">
                    <label for="motif-{{ $invitation->id }}">Pourquoi&nbsp;? (obligatoire)</label>
                    <input id="motif-{{ $invitation->id }}" type="text" name="motif" maxlength="500" required>
                    @if (old('invitation_annulee') === $invitation->id)<x-erreur champ="motif" viser/>@endif
                    <button type="submit" value="retirer">Annuler l’invitation</button>
                </form>
            </details>
        @endif
    </details>
</article>
