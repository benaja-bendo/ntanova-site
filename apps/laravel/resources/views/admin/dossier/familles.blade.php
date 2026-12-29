{{-- Synthèse lecture seule de ce que la page publique montre aujourd'hui. Toute édition passe par la session d'intervention. --}}
@php($optionsSite = $site->optionsPage())
<section data-bloc="familles" aria-labelledby="titre-familles">
    <h2 id="titre-familles"><x-public.icone nom="oeil"/>{{ $etat['familles'] }}</h2>
    @if ($niveau)
        <p class="niveau-dossier"><a href="#niveau"><x-niveau :niveau="$niveau->niveau"/> <span>Niveau {{ $niveau->niveau->rang() }} sur 4</span></a></p>
    @endif
    <div class="dossier">
        @foreach ($groupes as $titre => $rubriques)
            <h3>{{ $titre }}</h3>
            <div class="admin-synthese-groupe">
                @foreach ($rubriques as $rubrique)
                    @php($estDesactivee = array_key_exists($rubrique['cle'], $optionsSite) && ! $optionsSite[$rubrique['cle']])
                    <div class="admin-synthese-ligne" data-rubrique="{{ $rubrique['cle'] }}">
                        <strong>
                            {{ $rubrique['titre'] }}
                            @if ($estDesactivee)<x-ui.etat ton="incomplet">Désactivée</x-ui.etat>@endif
                            @if ($rubrique['attente'])<x-ui.etat>{{ $rubrique['attente'] }}</x-ui.etat>@endif
                        </strong>
                        @if ($rubrique['valeur'] !== null)
                            <span>{{ $rubrique['valeur'] }}</span>
                        @else
                            <span class="indication pp-vide-tiret" aria-label="Non renseigné">—</span>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach

        @if ($site->private_status === 'ouvert')
            <div class="mt-4 pt-3 border-t border-[#eceae2]">
                <p class="indication mt-0 mb-2">Pour modifier le contenu de la page publique, ouvre une session d’intervention dans l’espace école.</p>
                @if ($aUnCompte)
                    <button type="button" class="pp-btn pp-btn-second secondaire" data-ouvrir-dialog="dialog-intervention-support">
                        <x-public.icone nom="acces"/>
                        <span>Intervenir en support sur la page</span>
                    </button>
                @else
                    <form method="post" action="{{ route('admin.catalogue.intervenir', $site) }}" class="m-0">
                        @csrf
                        <input type="hidden" name="destination" value="page">
                        <button type="submit" class="pp-btn pp-btn-second secondaire">
                            <x-public.icone nom="crayon"/>
                            <span>Modifier via la page publique</span>
                        </button>
                    </form>
                @endif
            </div>
        @endif
    </div>
</section>
