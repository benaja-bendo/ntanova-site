@props(['message', 'mandat' => null])
<a class="choix" href="{{ $mandat ? route('ecole.dialogue.lire', [$mandat, $message]) : route('dialogue.lire', $message) }}">
    <strong>{{ \App\Models\SchoolEnquiry::SUJETS[$message->topic] }}</strong>
    <span>{{ $message->destination }}</span>
    <span>
        @if ($mandat)
            {{ $message->answered_at ? 'Réponse envoyée' : 'À traiter' }}
        @else
            {{ $message->etat() }}
        @endif
        · <time datetime="{{ $message->consented_at->toAtomString() }}">{{ $message->consented_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y · H:i') }}</time>
    </span>
</a>
