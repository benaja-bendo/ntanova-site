@if($paginator->hasPages())
<nav class="pagination" aria-label="Pages de résultats">
    @if(!$paginator->onFirstPage())<a href="{{ $paginator->previousPageUrl() }}" rel="prev"><x-public.icone nom="retour"/>Précédente</a>@endif
    @foreach($elements as $element)
        @if(is_string($element))
            <span class="numero" aria-hidden="true">…</span>
        @else
            @foreach($element as $page => $adresse)
                @if($page === $paginator->currentPage())
                    <span class="numero" aria-current="page"><span class="hors-ecran">Page </span>{{ $page }}</span>
                @else
                    <a class="numero" href="{{ $adresse }}"><span class="hors-ecran">Page </span>{{ $page }}</a>
                @endif
            @endforeach
        @endif
    @endforeach
    @if($paginator->hasMorePages())<a href="{{ $paginator->nextPageUrl() }}" rel="next">Suivante<x-public.icone nom="fleche"/></a>@endif
</nav>
@endif
