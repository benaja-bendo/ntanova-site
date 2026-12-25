@use('App\Support\AdressesEcole')
@php($plusieurs = $sites->count() > 1)
<x-mise-en-page :mandat="$mandat" :titre="$mandat->institution->name" :ecole="$mandat->institution">
    <x-slot:entete>@include('ecole.accueil.tete')</x-slot:entete>

    <div class="accueil-ecole">
        <div>
            @include('ecole.accueil.premier')

            @if ($ensuite->isNotEmpty())
                <section aria-labelledby="titre-ensuite">
                    <h2 id="titre-ensuite">{{ $prioritaire ? 'Ensuite' : 'À savoir' }}</h2>
                    <div class="lignes-courtes">
                        @foreach ($ensuite as $geste)
                            <x-ui.ligne href="{{ $geste['adresse'] }}">
                                <strong>{{ $geste['titre'] }}</strong>
                                <span>{{ implode(' · ', array_filter([$geste['etiquette'], $plusieurs ? $geste['lieu']?->displayName($sites) : null])) }}</span>
                            </x-ui.ligne>
                        @endforeach
                    </div>
                </section>
            @endif

            @if ($manques)
                <section aria-labelledby="titre-manques">
                    <h2 id="titre-manques">Ce qui manque aux familles</h2>
                    <p class="manques-ecole">Pas encore sur votre page.</p>
                    <div class="lignes-courtes">
                        @foreach ($manques as $manque)
                            <x-ui.ligne href="{{ $manque['adresse'] }}" data-manque="{{ $manque['cle'] }}">
                                <strong>{{ $manque['bouton'] }}</strong>
                                @if ($plusieurs)<span>{{ $manque['lieu']->displayName($sites) }}</span>@endif
                            </x-ui.ligne>
                        @endforeach
                    </div>
                </section>
            @endif

            @if ($peutQuestions || $directeur)
                <section aria-labelledby="titre-echanges">
                    <h2 id="titre-echanges">{{ $directeur ? 'Échanges et équipe' : 'Échanges' }}</h2>
                    <div class="lignes-courtes">
                        @if ($peutQuestions)
                            <x-ui.ligne href="{{ AdressesEcole::questions($mandat) }}">
                                <strong>Questions reçues</strong>
                                <span>{{ $questions ? $questions.' à traiter' : 'Aucune question en attente' }}@if ($questionsNonLues) · {{ $questionsNonLues }} non {{ $questionsNonLues === 1 ? 'lue' : 'lues' }}@endif</span>
                            </x-ui.ligne>
                        @endif
                        @if ($directeur)
                            <x-ui.ligne href="{{ AdressesEcole::equipe($mandat) }}"><strong>Mon équipe</strong></x-ui.ligne>
                            <x-ui.ligne href="{{ AdressesEcole::fonctions($mandat) }}"><strong>Adapter les fonctions</strong></x-ui.ligne>
                            <x-ui.ligne href="{{ AdressesEcole::invitations($mandat) }}"><strong>Inviter un gestionnaire de page</strong></x-ui.ligne>
                            <x-ui.ligne href="{{ AdressesEcole::difficultes($mandat) }}"><strong>Difficultés transmises à la direction{{ $difficultes ? ' ('.$difficultes.')' : '' }}</strong></x-ui.ligne>
                        @endif
                    </div>
                </section>
            @endif
        </div>

        <div>
            <section aria-labelledby="titre-page">
                <h2 id="titre-page">{{ $plusieurs ? 'Ma page, lieu par lieu' : 'Ma page' }}</h2>
                @forelse ($sites as $site)
                    @include('ecole.accueil.lieu')
                @empty
                    <x-ui.vide>Aucune page à gérer avec cette fonction.</x-ui.vide>
                @endforelse
            </section>

            @if ($sitesScolaires->isNotEmpty() || $sitesArchives->isNotEmpty())
                <section aria-labelledby="titre-outils">
                    <h2 id="titre-outils">Outils privés</h2>
                    <div class="lignes-courtes">
                        @foreach ($sitesScolaires as $site)
                            <x-ui.ligne href="{{ route('scolarite.gestion', [$mandat, $site]) }}"><strong>Dossiers et inscriptions</strong><span>{{ $plusieurs ? $site->displayName($sites).' · ' : '' }}Essai fictif</span></x-ui.ligne>
                        @endforeach
                        @foreach ($sitesArchives as $site)
                            <x-ui.ligne href="{{ route('archives.gestion', [$mandat, $site]) }}"><strong>Accès aux archives</strong><span>{{ $plusieurs ? $site->displayName($sites).' · ' : '' }}Essai fictif</span></x-ui.ligne>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>
    </div>
</x-mise-en-page>
