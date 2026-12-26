@props(['site' => null])
{{-- Juste après « Publier » ou « Refuser » : ce qu'on vient de décider se relit ici, une fois, avant la demande suivante. --}}
<section class="demande-traitee" aria-labelledby="titre-traitee">
    <h2 id="titre-traitee">La demande que tu viens de traiter</h2>
    {{ $slot }}
    @if ($site?->publication === \App\Enums\Publication::Publiee && $site->public_number)
        <p><a href="{{ $site->adressePublique() }}/">Voir la page publique de cette école</a></p>
    @endif
</section>
