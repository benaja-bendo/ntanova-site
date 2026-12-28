{{-- La recherche en haut de l’annuaire. Au téléphone, une seule ligne la résume ; « Modifier » ouvre les deux champs, même sans script. --}}
<div class="an-tete">
    <div class="cadre">
        <nav class="chemin" aria-label="Fil d’Ariane"><a href="{{ route('accueil') }}">Accueil</a><span>Écoles et formations</span></nav>
        <h1>Écoles et formations</h1>
        <div class="an-recherche">
            <a class="an-resume" href="#q">
                <x-public.icone nom="recherche"/>
                <span>{{ $criteres->intitule() ?: 'École, formation, lieu' }}</span>
                <strong>{{ $criteres->intitule() ? 'Modifier' : 'Chercher' }}</strong>
            </a>
            {{-- « autocomplete » : le navigateur ne remet pas au retour des filtres que la page n’a pas appliqués. --}}
            <form id="recherche" action="{{ route('annuaire') }}/" role="search" method="get" autocomplete="off" data-recherche="resultats">
                <x-public.champs :criteres="$criteres">
                    @foreach(array_unique([...array_values($filtres['ville'] ?? []),...array_values($filtres['arrondissement'] ?? [])]) as $lieu)
                        <option value="{{ $lieu }}"></option>
                    @endforeach
                </x-public.champs>
                @if($criteres->carte())<input type="hidden" name="vue" value="carte">@endif
                @foreach(['cadre','tri'] as $cle)
                    @if($criteres->valeur($cle))<input type="hidden" name="{{ $cle }}" value="{{ $criteres->valeur($cle) }}">@endif
                @endforeach
            </form>
        </div>
    </div>
</div>
