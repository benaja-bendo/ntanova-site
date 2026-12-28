@php
    $total = $sites->total();
    $derniere = $criteres->affiner(['page' => $total && $sites->lastPage() > 1 ? $sites->lastPage() : null]);
@endphp
<x-public.page vitrine titre="Page de résultats absente" description="Cette page de résultats n’existe plus." rubrique="ecoles" :indexable="false" :canonique="false"
    :assets="['resources/css/recherche.css','resources/css/annuaire.css','resources/js/recherche.js']">
    <div class="cadre annuaire an-message">
        <h1>Cette page de résultats n’existe plus</h1>
        <p>{{ $total ? 'La recherche compte maintenant '.$total.' '.($total>1 ? 'résultats' : 'résultat').($sites->lastPage()>1 ? ' sur '.$sites->lastPage().' pages.' : '.') : 'La recherche ne donne plus de résultat.' }}</p>
        <div class="actions">
            <a class="bouton" href="{{ $derniere }}">{{ $total ? 'Voir la dernière page' : 'Reprendre la recherche' }}</a>
            <a class="lien-icone" href="{{ route('annuaire') }}/">Voir tout l’annuaire</a>
        </div>
    </div>
</x-public.page>
