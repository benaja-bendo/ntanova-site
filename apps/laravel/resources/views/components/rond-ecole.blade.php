@props(['ecole'=>null])
@php($identite = new \App\Support\IdentiteEcole($ecole))
<span aria-hidden="true" class="rond-ecole" style="background-color:{{ $identite->couleur }};color:{{ $identite->encre }}">
    @if($identite->pirogue)
        <svg data-embleme="pirogue" viewBox="0 0 42 42" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
            <path fill="currentColor" stroke="none" d="M4 20Q21 27 38 20L32 29H10ZM20 5V20H9Q16 13 20 5ZM23 10V20L33 18Z"/>
            <path d="M6 33q4 4 8 0t8 0t8 0t7 0"/>
        </svg>
    @else
        {{-- Tracés Tabler school (MIT) du registre ecoleToque. --}}
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 9l-10 -4l-10 4l10 4l10 -4v6"/><path d="M6 10.6v5.4a6 3 0 0 0 12 0v-5.4"/>
        </svg>
    @endif
</span>
