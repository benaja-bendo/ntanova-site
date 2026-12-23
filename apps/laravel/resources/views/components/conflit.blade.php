@props(['conflit', 'ecole' => false, 'assistee' => false, 'annuler' => false, 'refuser' => false, 'preciser' => false, 'nouvelle' => null])
@use('App\Actions\Pages\ConflitElement')
{{-- Une demande dépassée : ce qui a changé, ce qui est en ligne, et seulement les gestes que la carte propose. --}}
<p class="attention">
    {{ $conflit->message() }}<br>
    @if ($ecole)
        {{ $assistee ? ConflitElement::NOUVELLE_VERSION : ConflitElement::DEPASSEE }}
    @elseif ($annuler)
        {{ ConflitElement::A_REPRENDRE }}
    @elseif ($refuser && $preciser)
        Refusez cette demande ou demandez une précision.
    @elseif ($refuser)
        Refusez cette demande.
    @elseif ($preciser)
        Demandez une précision, ou laissez la personne qui décide la refuser.
    @else
        Elle ne peut plus être publiée telle quelle.
    @endif
</p>
@if ($nouvelle)
    <p><a class="action-secondaire" href="{{ $nouvelle }}">Envoyer une nouvelle demande</a></p>
@endif
