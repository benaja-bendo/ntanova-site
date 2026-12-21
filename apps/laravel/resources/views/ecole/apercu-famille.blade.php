@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Support\Enseignement')
<x-mise-en-page :titre="'Aperçu famille · '.$nom" :ecole="$ecole">
    <div class="apercu-bandeau" role="region" aria-label="Bandeau d’aperçu">
        <p class="mt-0"><strong>Aperçu famille</strong> — Voici exactement les renseignements publiés visibles sans compte sur la page nº {{ $numero }}.</p>
        <p class="mb-0">
            <a class="action" href="{{ $retourMaPage }}">Revenir à Ma page</a>
            <a class="action-secondaire" href="{{ $site->adressePublique() }}/">Ouvrir l’adresse publique</a>
        </p>
    </div>

    @if ($enAttente->isNotEmpty())
        <section class="dossier" aria-label="Modifications non encore visibles">
            <h2 class="mt-0">En attente de validation NTanova (pas encore visibles des familles)</h2>
            <ul>
                @foreach ($enAttente as $item)
                    <li>
                        @if ($item->urgent)<span class="pastille-etat pastille-urgent">Urgent</span>@endif
                        <strong>{{ CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section }}</strong> :
                        {{ ContenuRubrique::resume($item) }}
                        ({{ CampusSectionProposal::ETATS[$item->status] ?? $item->status }})
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <article class="dossier">
        <header>
            <h2 class="mt-0">{{ $nom }}</h2>
            @if ($site->label && $site->label !== $nom)<p><strong>{{ $site->label }}</strong></p>@endif
            <p class="indication">{{ implode(' · ', array_filter([$lieu, $type])) }}</p>
            @if ($resume)<p>{{ $resume }}</p>@endif
        </header>

        @if ($couverture)
            <p><img src="{{ route('annuaire.media', [$numero, $couverture->public_code, 'apercu']) }}" alt="{{ $couverture->alt_text ?: $nom }}" width="360"></p>
        @endif

        @if ($telephone)
            <p><strong>Téléphone affiché :</strong> {{ $telephone }} — <span class="indication">{{ $sourceTelephone }}</span></p>
        @else
            <p class="indication">Aucun numéro public affiché.</p>
        @endif

        @if ($formations->isNotEmpty())
            <h3>Formations ({{ $formations->count() }})</h3>
            <ul>
                @foreach ($formations as $formation)
                    <li><strong>{{ $formation->title }}</strong> · {{ implode(' · ', [Enseignement::CYCLES[$formation->cycle] ?? $formation->cycle, ...Enseignement::details($formation)]) }}</li>
                @endforeach
            </ul>
        @elseif ($cycles)
            <h3>Niveaux enseignés</h3>
            <p>{{ implode(' · ', $cycles) }}</p>
        @endif

        @if ($mot)
            <h3>Le mot de la direction</h3>
            <blockquote>{{ $mot }}</blockquote>
        @endif

        @if ($inscriptions->isNotEmpty())
            <h3>Admissions</h3>
            @foreach ($inscriptions as $dossier)
                <p><strong>{{ $dossier['school_year'] }}</strong> @if (!empty($dossier['where_to_apply'])) · {{ $dossier['where_to_apply'] }}@endif</p>
            @endforeach
        @endif

        @if ($equipements)
            <h3>Sur place</h3>
            <p>{{ collect($equipements)->map(fn (array $f): string => $f['nom'].' ('.$f['etat'].')')->implode(' · ') }}</p>
        @endif

        @if ($agrements->isNotEmpty())
            <h3>Références administratives</h3>
            <ul>
                @foreach ($agrements as $acte)
                    <li>{{ ($acte['custom_kind'] ?? null) ?: (ContenuRubrique::GENRES_AGREMENT[$acte['kind'] ?? ''] ?? 'Référence') }} · {{ $acte['reference'] ?? '' }}</li>
                @endforeach
            </ul>
        @endif

        @if ($actualites->isNotEmpty())
            <h3>Actualités</h3>
            <ul>
                @foreach ($actualites as $article)
                    <li><strong>{{ $article['title'] }}</strong> — {{ $article['body'] }}</li>
                @endforeach
            </ul>
        @endif

        @if ($galerie->isNotEmpty())
            <h3>Galerie ({{ $galerie->count() }} photo(s))</h3>
            <p>
                @foreach ($galerie as $photo)
                    <img src="{{ route('annuaire.media', [$numero, $photo->public_code, 'apercu']) }}" alt="{{ $photo->alt_text ?: ($photo->caption ?: $nom) }}" width="160">
                @endforeach
            </p>
        @endif
    </article>
</x-mise-en-page>
