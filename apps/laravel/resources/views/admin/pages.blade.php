{{-- D'une page de liste à l'autre : deux boutons au pouce, et où l'on en est. --}}
@if ($paginator->hasPages())
<nav class="pages-liste" aria-label="Pages de la liste">
    @if ($paginator->onFirstPage())<span></span>@else<x-ui.bouton href="{{ $paginator->previousPageUrl() }}" rel="prev" second>Précédente</x-ui.bouton>@endif
    <p>Page {{ $paginator->currentPage() }} sur {{ $paginator->lastPage() }}</p>
    @if ($paginator->hasMorePages())<x-ui.bouton href="{{ $paginator->nextPageUrl() }}" rel="next" second>Suivante</x-ui.bouton>@else<span></span>@endif
</nav>
@endif
