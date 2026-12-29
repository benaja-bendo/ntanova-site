{{-- Une page pas encore en ligne : son contenu, sans la mise en page publique qu'elle n'a pas encore. --}}
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Support\Enseignement')
<x-mise-en-page :mandat="$mandat" :titre="($candidat ? 'Prévisualisation de modification' : 'Aperçu famille').' · '.$nom" :ecole="$ecole">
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
            <x-ui.bouton href="{{ $retourMaPage }}">Revenir à la page publique</x-ui.bouton>
            @if ($estPubliee)
                <x-ui.bouton href="{{ $site->adressePublique() }}/" second>Voir la page publique</x-ui.bouton>
            @endif
        </p>
    </div>

    @if (! empty($suivisUnifies))
        <x-ui.bloc aria-label="Modifications pas encore visibles">
            <h2 class="mt-0">{{ $mandat ? 'Vos demandes' : 'Demandes en cours' }} ({{ count($suivisUnifies) }})</h2>
            <ul>
                @foreach ($suivisUnifies as $suivi)
                    <li>
                        @if ($suivi['urgent'])<x-ui.etat ton="urgent">Urgent</x-ui.etat>@endif
                        <strong>{{ $suivi['titre'] }}</strong> : {{ $suivi['resume'] }}
                        — <x-ui.etat :ton="$suivi['pastille']">{{ $suivi['etat'] }}</x-ui.etat>
                        <a href="{{ $suivi['url'] }}">Voir le suivi</a>
                    </li>
                @endforeach
            </ul>
        </x-ui.bloc>
    @endif

    <article class="dossier fiche" data-apercu="1" data-version-page="{{ $site->page_version }}">
        @include('ecole.apercu.fiche')
    </article>
</x-mise-en-page>
