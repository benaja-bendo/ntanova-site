{{-- Rien n'est encore écrit ici : quitter est un simple lien. Lu par NTanova, et par un promoteur : sa page donne ses propres phrases. --}}
<x-mise-en-page :titre="$consequence->titre" :ecole="$ecole ?? null">
    @if ($lue['changee'])<x-ui.message>{{ $aRelire ?? 'Ça a changé depuis ta dernière lecture. Relis avant de confirmer.' }}</x-ui.message>@endif
    <section class="dossier" aria-label="Ce qui va changer">
        <dl class="qui-ou">
            @foreach ($consequence->reperes as $nom => $valeur)
                <div><dt>{{ $nom }}</dt><dd>{{ $valeur }}</dd></div>
            @endforeach
        </dl>
        @if ($consequence->image)
            <figure class="photo-relue">
                <img src="{{ $consequence->image['url'] }}" alt="{{ $consequence->image['alt'] }}" width="{{ $consequence->image['largeur'] }}" height="{{ $consequence->image['hauteur'] }}">
                <figcaption><strong>{{ $consequence->image['nom'] }}</strong></figcaption>
            </figure>
        @endif
        @if ($consequence->citation)<blockquote>{{ $consequence->citation }}</blockquote>@endif
        <p class="consequence">{{ $consequence->phrase }}</p>
        @if ($consequence->alerte)<x-ui.message>{{ $consequence->alerte }}</x-ui.message>@endif
        @if ($consequence->details)
            <ul class="suites">
                @foreach ($consequence->details as $detail)<li>{{ $detail }}</li>@endforeach
            </ul>
        @endif
    </section>
    <form method="post" action="{{ $lue['adresse'] }}" class="actions">
        @csrf
        <input type="hidden" name="relecture" value="{{ $cle }}">
        <x-ui.bouton :value="$consequence->retire ? 'retirer' : null">{{ $consequence->bouton }}</x-ui.bouton>
        <x-ui.bouton :href="$lue['retour']" second>{{ $consequence->renoncer }}</x-ui.bouton>
        <x-ui.bouton name="modifier" value="1" second data-patience="Retour…">Modifier</x-ui.bouton>
    </form>
</x-mise-en-page>
