@use('App\Actions\Pages\PresenterSite')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Support\Enseignement')
<x-mise-en-page :titre="($candidat ? 'Prévisualisation de modification' : 'Aperçu famille').' · '.$nom" :ecole="$ecole">
    <div class="apercu-bandeau" role="region" aria-label="Bandeau d’aperçu">
        @if ($candidat)
            <p class="mt-0">
                <strong>Prévisualisation {{ $candidat->assistee() ? 'de la correction préparée par NTanova' : 'de votre modification' }} (brouillon privé, non partageable)</strong> —
                Simulation de « {{ ContenuRubrique::resume($candidat) }} » avant diffusion. La page publique reste inchangée tant que NTanova n’a pas validé et publié.
            </p>
        @else
            <p class="mt-0">
                <strong>Aperçu famille</strong> — Rendu fidèle de la page publique (nº {{ $numero ?: 'brouillon' }}, révision v{{ $site->page_version }}), incluant les formations, groupes, créneaux, états complets et frais publiés.
            </p>
        @endif
        <p class="mb-0">
            <a class="action" href="{{ $retourMaPage }}">Revenir à Ma page</a>
            @if ($estPubliee)
                <a class="action-secondaire" href="{{ $site->adressePublique() }}/">Voir la page publique</a>
            @endif
        </p>
    </div>

    @if (! empty($suivisUnifies))
        <section class="dossier" aria-label="Modifications pas encore visibles">
            <h2 class="mt-0">En cours de vérification ({{ count($suivisUnifies) }})</h2>
            <ul>
                @foreach ($suivisUnifies as $suivi)
                    <li>
                        @if ($suivi['urgent'])<span class="pastille-etat pastille-urgent">Urgent</span>@endif
                        <strong>{{ $suivi['titre'] }}</strong> : {{ $suivi['resume'] }}
                        — <span class="pastille-etat {{ $suivi['pastille'] }}">{{ $suivi['etat'] }}</span>
                        <a href="{{ $suivi['url'] }}">Voir le suivi</a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <article class="dossier fiche" data-apercu="1" data-version-page="{{ $site->page_version }}">
        <header>
            <h2 class="mt-0">{{ $nom }}</h2>
            @if ($site->label && $site->label !== $nom)<p><strong>{{ $site->label }}</strong></p>@endif
            <p class="indication">{{ implode(' · ', array_filter([$lieu, $type])) }}</p>
            @if ($resume)<p>{{ $resume }}</p>@endif
            <p class="indication">
                @if ($site->surveyed_at) Vu sur place le {{ Enseignement::date($site->surveyed_at) }} · @endif
                @if ($confirmation) Page confirmée par la direction le {{ $confirmation }}. @else Page non encore confirmée par la direction. @endif
            </p>
        </header>

        @if ($detail || $classe)
            <div class="choix-recu">
                <p class="etiquette">Sélection prévisualisée</p>
                @if ($detail)
                    @include('fiche.formation', ['formation' => $detail, 'selectionnee' => true])
                @else
                    <h3>{{ $classe }}</h3>
                @endif
            </div>
        @endif

        @if ($couverture && $estPubliee)
            <p><img src="{{ route('annuaire.media', [$numero, $couverture->public_code, 'apercu']) }}" alt="{{ $couverture->alt_text ?: $nom }}" width="360"></p>
        @endif

        @if ($telephone)
            <p><strong>Téléphone affiché :</strong> {{ $telephone }} — <span class="indication">{{ $sourceTelephone }}</span></p>
        @else
            <p class="indication">{{ $sansContact ? PresenterSite::SANS_CONTACT : 'Aucun numéro public affiché.' }}</p>
        @endif
        <p class="indication">Premier bouton en haut de la page : « {{ PresenterSite::ACTIONS[$premiereAction] }} ».</p>

        @php($avecFrais = isset($rubriques['frais']) || $frais->isNotEmpty())
        @include('fiche.cours')
        @include('fiche.renseignements')
        @include('fiche.complements')
        @include('fiche.lieu')
    </article>
</x-mise-en-page>
