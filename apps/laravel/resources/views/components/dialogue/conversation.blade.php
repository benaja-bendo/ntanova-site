@use('App\Models\SchoolEnquiry')
@props(['questions', 'ouverte' => false])
{{-- Une ligne de la liste : une école, où l'échange en est. Le texte de la personne n'y est pas recopié. --}}
@php
    $derniere = $questions->first();
    [$nom, $lieu] = SchoolEnquiry::nomEtLieu($derniere->destination);
    $nonLu = $questions->contains(fn ($q) => $q->estNonLuPourVisiteur());
    $date = $derniere->dateDernierMessage()->copy()->timezone('Africa/Brazzaville');
@endphp
<li>
    <a @class(['conv', 'conv-non-lue' => $nonLu]) href="{{ route('dialogue.lire', $derniere) }}" @if ($ouverte) aria-current="true" @endif>
        <span class="conv-rond" aria-hidden="true">{{ Str::upper(Str::substr($nom, 0, 1)) }}</span>
        <span class="conv-haut">
            <strong>{{ $nom }}</strong>
            <time datetime="{{ $date->toAtomString() }}">{{ $date->isToday() ? $date->isoFormat('HH[ h ]mm') : $date->isoFormat('D MMM') }}</time>
        </span>
        <span class="conv-apercu">
            @if ($derniere->answered_at && $derniere->dernierCote() === 'ecole')
                {{ $derniere->debutDeLaReponse() }}
            @else
                Vous · {{ SchoolEnquiry::SUJETS[$derniere->topic] }}
            @endif
        </span>
        <span class="conv-etat">
            <span class="pastille-etat">{{ $derniere->etat() }}</span>
            @if ($nonLu)<b class="conv-neuf"><span class="sr-only">Non lu</span></b>@endif
        </span>
        @if ($lieu)<span class="sr-only">{{ $lieu }}</span>@endif
    </a>
</li>
