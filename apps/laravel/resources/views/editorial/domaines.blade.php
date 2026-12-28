@use(App\Support\AdressesPubliques)
@use(App\Support\Enseignement)

<x-public.page vitrine titre="Les domaines d’études au Congo-Brazzaville"
    description="Parcourez les domaines de formation et voyez où ils s’enseignent, d’après les fiches publiées au Congo-Brazzaville."
    rubrique="orienter" :assets="['resources/css/orientation.css', 'resources/js/orientation.js']">
    <x-orientation.intro titre="Les domaines d’études" :chemin="['S’orienter' => route('orienter').'/']" courant="Domaines" dessin="matieres">
        <p>Choisissez un domaine pour voir où il s’enseigne.</p>
    </x-orientation.intro>

    @php
        $avec = array_filter($groupes, fn (array $groupe) => $groupe['sites'] > 0);
        // Les domaines sans fiche se réunissent en bas : une seule mention, pas une par ligne.
        $sans = [];
        foreach ($groupes as $groupe) {
            $sans += array_filter($groupe['domaines'], fn (array $domaine) => ! $domaine['sites']);
        }
    @endphp
    <div class="cadre or-bloc">
        <div class="or-familles">
            @foreach($avec as $groupe)
                <section aria-labelledby="famille-{{ $groupe['code'] }}">
                    <div class="or-famille">
                        <img src="/build/assets/orientation/{{ $groupe['dessin'] }}.svg" width="84" height="60" loading="lazy" alt="">
                        <h2 id="famille-{{ $groupe['code'] }}">{{ $groupe['titre'] }}</h2>
                    </div>
                    <ul class="or-lignes">
                        @foreach(array_filter($groupe['domaines'], fn (array $domaine) => $domaine['sites']) as $slug => $domaine)
                            <li>
                                <x-orientation.ligne :href="route('orienter.domaine', $slug).'/'" :titre="$domaine['titre']"
                                    :detail="Enseignement::nombre($domaine['sites'], 'site', 'sites')"/>
                            </li>
                        @endforeach
                    </ul>
                    @if(count(array_filter($groupe['domaines'], fn (array $domaine) => $domaine['sites'])) > 1)
                        <a class="lien-icone" href="{{ $groupe['lien'] }}">Tout le groupe · {{ Enseignement::nombre($groupe['sites'], 'site', 'sites') }} <x-public.icone nom="fleche"/></a>
                    @endif
                </section>
            @endforeach
        </div>

        @if($autres)
            <ul class="or-lignes or-autres">
                <li><x-orientation.ligne :href="AdressesPubliques::annuaire(['domaine' => 'autre'])" titre="Autres domaines" :detail="Enseignement::nombre($autres, 'site', 'sites')"/></li>
            </ul>
        @endif

        @if($sans)
            <section class="or-panneau or-sans" aria-labelledby="titre-sans">
                <h2 id="titre-sans">Pas encore de formation publiée</h2>
                <ul>
                    @foreach($sans as $slug => $domaine)
                        <li><a href="{{ route('orienter.domaine', $slug) }}/">{{ $domaine['titre'] }}</a></li>
                    @endforeach
                </ul>
                <a class="lien-icone" href="/contribuer/?type=manque">Signaler une école <x-public.icone nom="fleche"/></a>
            </section>
        @endif
        <p class="note">Comptage du {{ Enseignement::date(now()) }}, à partir des seules fiches publiées. Les groupes suivent la CITE-F 2013 de l’UNESCO.</p>
    </div>
</x-public.page>
