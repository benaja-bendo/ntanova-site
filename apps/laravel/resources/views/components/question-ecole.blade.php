@props(['message', 'mandat' => null])
<a class="choix" href="{{ $mandat ? \App\Support\AdressesEcole::question($mandat, $message) : route('dialogue.lire', $message) }}">
    <strong>{{ \App\Models\SchoolEnquiry::SUJETS[$message->topic] }}@if ($message->context_label) · {{ $message->context_label }}@endif</strong>
    <span>{{ $message->destination }}</span>
    <span>
        @if ($mandat)
            @if ($message->abuse_reported_at)
                Clos (abus signalé)
            @elseif ($message->closed_at)
                Échange clos
            @elseif (! $message->answered_at)
                À traiter
            @elseif ($message->dernierCote() === 'visiteur')
                Précision à traiter
            @else
                Réponse envoyée
            @endif
        @else
            {{ $message->etat() }}
        @endif
        · <time datetime="{{ $message->consented_at->toAtomString() }}">{{ $message->consented_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y · H:i') }}</time>
    </span>
</a>
