<x-mise-en-page :titre="$nom" :public="true">
    <nav aria-label="Retour à l’annuaire"><a href="{{ route('annuaire') }}/">← Retour à l’annuaire</a></nav>
    <div class="details-publics">
        <div>
            <header class="identite-publique">
                <x-rond-ecole :ecole="$ecole"/>
                <div>
                    <p class="surtitre">{{ config('espaces.simulation') ? 'Exemple' : 'Fiche publique' }} · nº {{ $numero }}</p>
                    <h1>{{ $nom }}</h1>
                    @if ($libelle)<p><strong>{{ $libelle }}</strong></p>@endif
                    @if ($lieu)<p>{{ $lieu }}</p>@endif
                </div>
            </header>
            <article class="rubrique">
                <h2>Horaires des cours</h2>
                <p data-horaires-servis="{{ $horaires }}" data-version="{{ $version }}" data-numero="{{ $numero }}">{{ $texte }}</p>
            </article>
            @foreach ($rubriques as $section=>$rubrique)
                <article class="rubrique">
                    <h2>{{ \App\Enums\RubriquePublique::from($section)->titre() }}</h2>
                    <section data-rubrique="{{ $section }}" data-numero="{{ $numero }}" data-edition="{{ $rubrique['edition'] }}">
                        @foreach ($rubrique['lignes'] as $ligne)
                            <p>{{ $ligne }}</p>
                        @endforeach
                    </section>
                </article>
            @endforeach
            @if ($confirmation)<p>Fiche confirmée par la direction le {{ $confirmation }}.</p>@endif
            <div class="rubrique partage">
                <h2>Partager la fiche</h2>
                <label for="lien-partage">Lien court, accessible sans compte</label>
                <input id="lien-partage" readonly value="{{ route('annuaire.numero',$numero) }}/">
                <button type="button" class="secondaire" data-copier hidden>Copier le lien</button>
                <span role="status" aria-live="polite"></span>
            </div>
        </div>
        <aside class="droits-ecole">
            <h2>Votre espace école</h2>
            <p>Retrouvez vos activités avec votre compte personnel NTanova.</p>
            <a class="action" href="{{ config('espaces.hotes') ? route('ecole.entree') : route('mon-compte') }}">Accéder à mon école</a>
            <h3>Vous n’avez pas encore accès ?</h3>
            @if(\App\Support\ServicesScolaires::actif())
                <a class="lien-compte" href="{{ route('scolarite.demandes', ['numero'=>$numero]) }}">Rejoindre cette école</a>
            @endif
            <a class="lien-compte" href="{{ route('representation.index', ['numero'=>$numero]) }}">Je représente cette école</a>
        </aside>
    </div>
</x-mise-en-page>
