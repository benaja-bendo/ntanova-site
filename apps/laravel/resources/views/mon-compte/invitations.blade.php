@foreach ($invitations as $invitation)
    <article class="dossier">
        <h3>{{ $invitation->institution->name }}@if ($invitation->campus) · {{ $invitation->campus->displayName() }}@endif</h3>
        <p>Ce que l’école vous confie&nbsp;: {{ \App\Support\AccesEnPhrases::confie($invitation) }}</p>
        @if ($invitation->fonction && ! $invitation->fonction->estLeModele())<p class="indication">Accès « {{ $invitation->fonction->name }} »</p>@endif
        <x-dates-mandat :debut="$invitation->access_starts_at ?? $invitation->takes_office_at" :fin="$invitation->access_ends_at"/>
        <p class="indication">Vous pouvez répondre jusqu’au {{ $invitation->expires_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.</p>
        <div class="gestes-invitation">
        <form method="POST" action="{{ route('mon-compte.invitations.accepter', $invitation) }}">
            @csrf
            <button type="submit">Accepter</button>
        </form>
        <form method="POST" action="{{ route('mon-compte.invitations.refuser', $invitation) }}">
            @csrf
            <x-ui.bouton second>Refuser</x-ui.bouton>
        </form>
        </div>
    </article>
@endforeach
