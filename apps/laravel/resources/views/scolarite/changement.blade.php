{{-- L'élève et ses parents comprennent ce qui a changé, et que rien d'autre n'a bougé. --}}
@if ($changement)
    <p>En {{ $changement['apres'] }} depuis le {{ $changement['le']->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}. Avant&nbsp;: {{ $changement['avant'] }}. Les notes et les documents d’avant restent ici.</p>
@endif
