<ul>
    @foreach ($resultats as $note)
        <li>{{ $note->subject }} · <strong>{{ $note->score }}/20</strong>{{ $note->classeDAvant($inscription) }}</li>
    @endforeach
</ul>
