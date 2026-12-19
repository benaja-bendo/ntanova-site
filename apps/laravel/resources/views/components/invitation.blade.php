@props(['invitation', 'annuler', 'renvoyer', 'admin' => false])
@php
    $etat = $invitation->effectiveStatus();
@endphp
<li>
    <strong>{{ $invitation->email }}</strong><br>
    {{ $invitation->role->libelle() }} · {{ $invitation->institution->name }}@if ($invitation->campus) · {{ $invitation->campus->displayName() }}@endif<br>
    {{ $etat->libelle() }}@if ($etat === \App\Enums\StatutInvitation::EnAttente), jusqu’au {{ $invitation->expires_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }}@endif

    @if ($etat === \App\Enums\StatutInvitation::EnAttente)
        <form method="POST" action="{{ $renvoyer }}">
            @csrf
            @if ($admin)
                <label><input type="checkbox" name="prolonger" value="1"> Repousser la date limite de 14 jours</label>
            @endif
            <button type="submit">Renvoyer le courrier</button>
        </form>
        <form method="POST" action="{{ $annuler }}">
            @csrf
            <label for="motif-{{ $invitation->id }}">Motif de l’annulation</label>
            <input id="motif-{{ $invitation->id }}" type="text" name="motif" maxlength="500" required>
            <button type="submit">Annuler l’invitation</button>
        </form>
    @endif
</li>
