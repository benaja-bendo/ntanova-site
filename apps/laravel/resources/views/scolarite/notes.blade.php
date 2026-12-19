<ul>
    @foreach ($resultats as $note)
        <li>{{ $note->subject }} · <strong>{{ $note->score }}/20</strong></li>
    @endforeach
</ul>
