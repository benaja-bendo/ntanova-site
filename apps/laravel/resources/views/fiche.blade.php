@use('App\Support\AdressesPubliques')
<x-public.page :titre="$titre" :description="$description" rubrique="ecoles" :canonique="$canonique"
    :image="$couverture ? AdressesPubliques::absolue(route('partage.photo', [$numero, $couverture->public_code], false)) : AdressesPubliques::absolue('partage/ecoles/'.$site->public_slug.'-'.$numero.'.png')" :donnees="$donnees" :assets="['resources/css/fiche.css', 'resources/js/retour-fiche.js', 'resources/js/partage.js']">
    @include('fiche.corps')
</x-public.page>
