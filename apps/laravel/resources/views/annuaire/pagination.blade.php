@if($paginator->hasPages())
<nav class="pagination actions" aria-label="Pages de résultats">
    @if(!$paginator->onFirstPage())<a href="{{ $paginator->previousPageUrl() }}" rel="prev"><x-public.icone nom="retour"/>Précédente</a>@endif
    <span>Page {{ $paginator->currentPage() }} sur {{ $paginator->lastPage() }}</span>
    @if($paginator->hasMorePages())<a href="{{ $paginator->nextPageUrl() }}" rel="next">Suivante<x-public.icone nom="fleche"/></a>@endif
</nav>
@endif
