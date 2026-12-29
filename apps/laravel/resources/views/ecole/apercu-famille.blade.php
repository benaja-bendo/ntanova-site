@use('App\Actions\Rubriques\ContenuRubrique')
{{-- La page publique elle-même : même contenu, même feuille de style. Seul le bandeau du haut est à l'école. --}}
<x-public.page vitrine :titre="($candidat ? 'Prévisualisation de modification' : 'Aperçu famille').' · '.$nom" :description="$description" rubrique="ecoles" :indexable="false"
    :racine="$racine" :assets="['resources/css/fiche.css', 'resources/js/fiche.js']">
    <x-slot:avant>
        <aside class="bandeau-apercu" aria-label="Bandeau d’aperçu">
            <div class="cadre">
                <a class="bouton" href="{{ $retourMaPage }}">Revenir à {{ $mandat ? 'la page publique' : 'la page' }}</a>
                <p>
                    @if ($candidat)
                        <strong>Prévisualisation {{ $candidat->assistee() ? 'de la correction préparée par NTanova' : 'de votre modification' }} (brouillon privé, non partageable)</strong>
                        {{ ContenuRubrique::resume($candidat) }}. Les familles ne voient pas encore ce changement.
                    @else
                        <strong>Aperçu famille</strong>
                        Voici ce que les familles lisent sur votre page.
                    @endif
                    @if ($suivisUnifies !== [])<a href="{{ $retourMaPage }}#suivi">{{ $mandat ? 'Vos demandes' : 'Demandes en cours' }} ({{ count($suivisUnifies) }})</a>@endif
                </p>
            </div>
        </aside>
    </x-slot:avant>
    @include('fiche.corps')
</x-public.page>
