<x-public.page vitrine titre="Écoles et formations" description="La recherche est momentanément indisponible." rubrique="ecoles" :indexable="false" :canonique="false"
    :assets="['resources/css/recherche.css','resources/css/annuaire.css','resources/js/recherche.js']">
    @include('annuaire.recherche', ['filtres' => []])
    <div class="cadre annuaire an-message">
        <h2>Un problème est survenu</h2>
        <p>Il vient de notre côté. Votre recherche est gardée : réessayez dans un moment.</p>
        <a class="bouton" href="{{ $criteres->lien(['page' => $criteres->valeur('page')]) }}"><x-public.icone nom="relancer"/>Réessayer</a>
    </div>
</x-public.page>
