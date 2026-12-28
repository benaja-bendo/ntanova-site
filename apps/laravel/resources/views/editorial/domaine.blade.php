@use(App\Support\Enseignement)

<x-public.page vitrine :titre="$titre.' : où se former au Congo-Brazzaville'"
    :description="'Les lieux qui publient une formation en '.$dans.' au Congo-Brazzaville, ville par ville.'"
    rubrique="orienter" :assets="['resources/css/orientation.css', 'resources/js/orientation.js']">
    <x-orientation.intro :titre="$titre" :chemin="['S’orienter' => route('orienter').'/', 'Domaines' => route('orienter.domaines').'/']" :courant="$titre" :dessin="$dessin"/>

    <div class="cadre or-colonnes or-bloc">
        <div>
            @if($demandee)
                <p class="alerte" role="status">Aucune formation en {{ $dans }} publiée à {{ $demandee }} pour le moment.</p>
                @if($total)
                    <div class="actions">
                        <a class="bouton" href="{{ $lien }}">Voir les formations en {{ $dans }} dans toutes les villes</a>
                        <a class="lien-icone" href="/contribuer/?type=manque">Signaler une école <x-public.icone nom="fleche"/></a>
                    </div>
                @endif
            @endif
            @if($total)
                <h2>Où souhaitez-vous apprendre&nbsp;?</h2>
                <ul class="or-lignes">
                    <li><x-orientation.ligne :href="$lien" titre="Tous les lieux" icone="carte" :detail="Enseignement::nombre($total, 'site', 'sites')"/></li>
                    @foreach($villes as $ville)
                        <li><x-orientation.ligne :href="$ville['lien']" :titre="$ville['nom']" icone="lieu" :detail="Enseignement::nombre($ville['sites'], 'site', 'sites')"/></li>
                    @endforeach
                </ul>
                @if($ailleurs)
                    <form class="or-ville" method="get">
                        <label for="ville">Votre ville n’est pas dans la liste&nbsp;?</label>
                        <div>
                            <select id="ville" name="ville" required>
                                <option value="">Choisir une ville</option>
                                @foreach($ailleurs as $nom)
                                    <option @selected($nom === $demandee)>{{ $nom }}</option>
                                @endforeach
                            </select>
                            <button class="bouton secondaire">Voir</button>
                        </div>
                    </form>
                @endif
            @else
                <h2>Aucune formation en {{ $dans }} publiée pour le moment</h2>
                <p>L’annuaire se complète au fil des publications. Une autre piste peut déjà vous mener à une offre.</p>
            @endif

            @if($autres)
                <h3>D’autres pistes publiées</h3>
                <ul class="or-lignes">
                    @foreach($autres as $slug => $autre)
                        <li><x-orientation.ligne :href="route('orienter.domaine', $slug).'/'" :titre="$autre['titre']" :detail="Enseignement::nombre($autre['sites'], 'site', 'sites')"/></li>
                    @endforeach
                </ul>
            @endif
            @unless($total)
                <div class="actions">
                    <a class="bouton" href="{{ route('orienter.domaines') }}/">Tous les domaines</a>
                    <a class="lien-icone" href="/contribuer/?type=manque">Signaler une école <x-public.icone nom="fleche"/></a>
                </div>
            @endunless
        </div>

        <aside class="or-panneau" aria-label="Repères sur ce domaine">
            @if($exemples)
                <h2>Exemples de formations</h2>
                <ul class="or-exemples">
                    @foreach($exemples as $exemple)
                        <li>{{ $exemple }}</li>
                    @endforeach
                </ul>
            @endif
            @if($activite)
                <h2>Pourquoi cette piste&nbsp;?</h2>
                <p>Elle part de l’activité «&nbsp;{{ $activite }}&nbsp;».</p>
                <p>{{ $conseil }}</p>
                @foreach($voisins as $slug => $voisin)
                    <p><a href="{{ route('orienter.domaine', $slug) }}/">Autre piste&nbsp;: {{ $voisin }}</a></p>
                @endforeach
            @endif
            <p class="note">Demandez à chaque établissement les conditions d’entrée, les horaires et le coût complet.</p>
            <a class="lien-icone" href="{{ route('orienter') }}/#o-activites" data-revenir>Revenir à mes activités <x-public.icone nom="fleche"/></a>
        </aside>
    </div>
</x-public.page>
