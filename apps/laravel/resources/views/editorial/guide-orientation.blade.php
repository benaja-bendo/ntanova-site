@use(App\Support\Enseignement)

<x-public.page vitrine :titre="$titre.' · S’orienter au Congo-Brazzaville'" :description="$description"
    rubrique="orienter" :assets="['resources/css/orientation.css', 'resources/js/orientation.js']">
    <x-orientation.intro :titre="$titre" :chemin="['S’orienter' => route('orienter').'/']" :courant="$titre" :dessin="$dessin">
        <p>{{ $intro }}</p>
    </x-orientation.intro>

    <div class="cadre or-colonnes or-bloc">
        <div>
            <h2>Que cherchez-vous&nbsp;?</h2>
            @if($choix)
                <ul class="or-lignes">
                    @foreach($choix as $option)
                        <li><x-orientation.ligne :href="$option['lien']" :titre="$option['titre']" :detail="Enseignement::nombre($option['sites'], 'site', 'sites')"/></li>
                    @endforeach
                </ul>
            @else
                <p>Aucune offre publiée pour le moment sur ce besoin.</p>
                <div class="actions">
                    <a class="bouton" href="{{ App\Support\AdressesPubliques::annuaire() }}">Parcourir tout l’annuaire</a>
                    <a class="lien-icone" href="/contribuer/?type=manque">Signaler une école <x-public.icone nom="fleche"/></a>
                </div>
            @endif
        </div>
        <aside class="or-panneau" aria-labelledby="titre-reflexion">
            <h2 id="titre-reflexion">Encore en réflexion&nbsp;?</h2>
            @if($guide === 'pour-un-enfant')
                <p>Les étapes et les passerelles, de la maternelle au lycée.</p>
                <a class="lien-icone" href="{{ route('orienter') }}/#o-parcours">Comprendre le parcours <x-public.icone nom="fleche"/></a>
            @else
                <p>Partez d’une activité que vous aimez pour voir les domaines possibles.</p>
                <a class="lien-icone" href="{{ route('orienter') }}/#o-activites">Partir de mes goûts <x-public.icone nom="fleche"/></a>
            @endif
            <a class="lien-icone" href="{{ route('orienter.domaines') }}/">Tous les domaines <x-public.icone nom="fleche"/></a>
        </aside>
    </div>
</x-public.page>
