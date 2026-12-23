@props(['conflit', 'ecole' => false, 'annuler' => false, 'refuser' => false, 'preciser' => false])
{{-- Une demande dépassée : ce qui a changé, ce qui est en ligne, et seulement les gestes que la carte propose. --}}
<p class="attention">
    {{ $conflit->message() }}<br>
    @if ($ecole)
        Votre demande est dépassée. Pour garder votre version, envoyez-en une nouvelle.
    @elseif ($annuler)
        Annulez cette demande, puis préparez-en une nouvelle.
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
