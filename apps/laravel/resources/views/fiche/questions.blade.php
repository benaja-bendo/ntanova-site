<section class="panneau questions">
    <h2>Avant de vous inscrire, demandez</h2>
    <ul id="questions">
        @foreach($questions as $question)<li>{{ $question }}</li>@endforeach
    </ul>
    <button class="bouton secondaire" type="button" data-copier="questions" hidden>Copier ces questions</button>
    <p class="note" role="status"></p>
</section>
