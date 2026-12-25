{{-- Ce que la page publique montre aujourd'hui, et rien de privé. Chaque ligne s'ouvre pour être corrigée. --}}
<section data-bloc="familles" aria-labelledby="titre-familles">
    <h2 id="titre-familles"><x-public.icone nom="oeil"/>{{ $etat['familles'] }}</h2>
    @if ($niveau)
        <p class="niveau-dossier"><a href="#niveau"><x-niveau :niveau="$niveau->niveau"/> <span>Niveau {{ $niveau->niveau->rang() }} sur 4</span></a></p>
    @endif
    <div class="dossier rubriques-dossier">
        @foreach ($groupes as $titre => $rubriques)
            <h3>{{ $titre }}</h3>
            <ul>
                @foreach ($rubriques as $rubrique)
                    <li data-rubrique="{{ $rubrique['cle'] }}">
                        <div>
                            @if ($rubrique['adresse'])<a href="{{ $rubrique['adresse'] }}">{{ $rubrique['titre'] }}</a>@else<strong>{{ $rubrique['titre'] }}</strong>@endif
                            <span @class(['indication' => $rubrique['valeur'] === null])>{{ $rubrique['valeur'] ?? 'Rien pour l’instant' }}</span>
                            @if ($rubrique['attente'])<x-ui.etat>{{ $rubrique['attente'] }}</x-ui.etat>@endif
                        </div>
                        @if ($rubrique['adresse'])<x-public.icone nom="chevron"/>@endif
                    </li>
                @endforeach
            </ul>
        @endforeach
    </div>
</section>
