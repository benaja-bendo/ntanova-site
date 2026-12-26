@use('App\Actions\Pages\BrouillonDeFrais')
{{-- Des prix, un par ligne, le montant d'abord. « gestes » : ils se changent ici ; sinon ils se lisent. --}}
<ul class="liste-prix">
    @foreach ($prix as $rang => $tarif)
        <li>
            <h3>{{ BrouillonDeFrais::nom($tarif) }}</h3>
            @if ($phrase = BrouillonDeFrais::phrase($tarif))
                <p class="prix-dit">{{ $phrase[1] }}</p>
                <p class="indication">{{ implode(' · ', [$phrase[0], ...array_slice($phrase, 2)]) }}</p>
            @else
                <p class="erreur">Il manque quelque chose à ce prix.@if ($gestes) Touchez « Changer ».@endif</p>
            @endif
            @if ($gestes)
                @foreach ($errors->get('tarifs.'.$rang.'.*') as $messages)
                    <p class="erreur" role="alert">{{ $messages[0] }}</p>
                @endforeach
                <div class="gestes-prix">
                    <a href="{{ $ici(['prix' => $rang + 1]) }}">Changer</a>
                    @if ($phrase && count($prix) < BrouillonDeFrais::MAXIMUM)<a href="{{ $ici(['copier' => $rang + 1]) }}">Copier pour d’autres</a>@endif
                    @if (count($prix) > 1)<button class="secondaire" name="oter" value="{{ $rang }}" data-patience="Un instant…">Ôter</button>@endif
                </div>
            @endif
        </li>
    @endforeach
</ul>
