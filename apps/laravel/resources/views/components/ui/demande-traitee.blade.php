@props(['site' => null, 'reste' => 0])
{{-- Juste après « Publier » ou « Refuser » : ce qu'on vient de décider se relit ici, une fois, avant la demande suivante. --}}
<section class="demande-traitee" aria-labelledby="titre-traitee">
    <h2 id="titre-traitee">La demande que tu viens de traiter</h2>
    @if ($reste > 0)
        <p class="reste">Il en reste {{ $reste === 1 ? 'une' : $reste }} · <a href="#suivante">Voir la suivante</a></p>
    @endif
    {{ $slot }}
    @if ($site?->publication === \App\Enums\Publication::Publiee && $site->public_number)
        <p><a class="lien-compte" href="{{ $site->adressePublique() }}/">Voir la page publique de cette école</a></p>
    @endif
</section>
