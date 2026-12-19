<p>{{ $cours->groupe->libelle() }}</p>
<p><strong>{{ $cours->etat() }}</strong></p>
@if (!$cours->accepted_at && !$cours->revoked_at)
    <p>Réponse avant le {{ $cours->invitation_expires_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }}.</p>
@endif
<x-dates-mandat :debut="$cours->starts_at" :fin="$cours->ends_at"/>
<details @if (!$cours->accepted_at) open @endif>
    <summary>Actions autorisées</summary>
    <ul>
    @foreach ($cours->permissions as $droit)
        <li>{{ \App\Models\TeachingAssignment::DROITS[$droit] }}</li>
    @endforeach
    </ul>
</details>
