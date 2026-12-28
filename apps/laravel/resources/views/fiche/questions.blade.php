<section class="panneau questions">
    <h2>Avant de vous inscrire, demandez</h2>
    <ul id="questions">
        @if(!$cycles || $formations->isEmpty())<li>Quelles classes sont proposées sur ce site cette année ?</li>@endif
        <li>Quels sont les jours et les heures des cours{{ $detail ? ' pour « '.$detail->title.' »' : '' }} ?</li>
        @unless($avecFrais)<li>Quels frais faut-il prévoir, et pour quelle période ?</li>@endunless
        <li>Quand peut-on s’inscrire et quels documents faut-il apporter ?</li>
    </ul>
    <button class="bouton secondaire" type="button" data-copier="questions" hidden>Copier ces questions</button>
    <p class="note" role="status"></p>
</section>
