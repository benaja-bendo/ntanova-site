@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
@php($plusieurs = $sites->count() > 1)
<x-mise-en-page :mandat="$mandat" :titre="$mandat->institution->name" :ecole="$mandat->institution">
    <x-slot:entete>@include('ecole.accueil.tete')</x-slot:entete>

    <div class="accueil-ecole">
        <div>
            @if (request()->boolean('bienvenue'))<x-ui.message ton="succes" role="status">{{ \App\Support\AccesEnPhrases::bienvenue($mandat) }}</x-ui.message>@endif
            @include('ecole.accueil.premier')

            @if ($ensuite->isNotEmpty())
                <section aria-labelledby="titre-ensuite">
                    <h2 id="titre-ensuite">{{ $prioritaire ? 'Ensuite' : 'À savoir' }}</h2>
                    <div class="lignes-courtes">
                        @foreach ($ensuite as $geste)
                            <x-ui.ligne href="{{ $geste['adresse'] }}">
                                <strong>{{ $geste['titre'] }}</strong>
                                <span>{{ implode(' · ', array_filter([$geste['revient'] ?? $geste['etiquette'], $plusieurs ? $geste['lieu']?->displayName($sites) : null])) }}</span>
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

            {{-- Les questions et l'équipe ont leur entrée dans le menu : ici, seulement ce qui attend. --}}
            {{-- Une question à laquelle répondre est déjà dite au-dessus. --}}
            @php($aLire = $prioritaire === null || collect([$prioritaire, ...$ensuite])->doesntContain('genre', 'question') ? $questionsNonLues : 0)
            @if ($aLire || $difficultes)
                <section aria-labelledby="titre-echanges">
                    <h2 id="titre-echanges">À lire</h2>
                    <div class="lignes-courtes">
                        @if ($aLire)
                            <x-ui.ligne href="{{ AdressesEcole::questions($mandat) }}"><strong>{{ Enseignement::nombre($aLire, 'question non lue', 'questions non lues') }}</strong></x-ui.ligne>
                        @endif
                        @if ($difficultes)
                            <x-ui.ligne href="{{ AdressesEcole::difficultes($mandat) }}"><strong>Difficultés d’accès transmises à la direction ({{ $difficultes }})</strong></x-ui.ligne>
                        @endif
                    </div>
                </section>
            @endif
        </div>

        <div>
            <section aria-labelledby="titre-page">
                <h2 id="titre-page">{{ $plusieurs ? 'Page publique, lieu par lieu' : 'Page publique' }}</h2>
                @forelse ($sites as $site)
                    @include('ecole.accueil.lieu')
                @empty
                    <x-ui.vide>La page de l’école ne vous est pas confiée.</x-ui.vide>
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
