<ul>
    @foreach ($resultats as $note)
        @if ($note->withdrawn_at)
            <li>{{ $note->subject }} · Note retirée par l’école le {{ $note->withdrawn_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}. Elle ne compte pas{{ $note->classeDAvant($inscription) }}</li>
        @else
            <li>{{ $note->subject }} · <strong>{{ $note->score }}/20</strong>{{ $note->classeDAvant($inscription) }}</li>
        @endif
    @endforeach
</ul>
