@use('App\Models\SchoolEnquiry')
@props(['questions', 'ouverte' => false])
{{-- Une ligne de la liste : une école, où l'échange en est. Le texte de la personne n'y est pas recopié. --}}
@php
    $derniere = $questions->first();
    [$nom, $lieu] = SchoolEnquiry::nomEtLieu($derniere->destination);
    $nonLu = $questions->contains(fn ($q) => $q->estNonLuPourVisiteur());
    $date = $derniere->dateDernierMessage()->copy()->timezone('Africa/Brazzaville');
    $close = $questions->every(fn ($q) => $q->estClos());
@endphp
<li>
    <a @class(['conv', 'conv-non-lue' => $nonLu, 'conv-close' => $close]) href="{{ route('dialogue.lire', $derniere) }}" @if ($ouverte) aria-current="true" @endif>
        <span class="conv-rond" aria-hidden="true">{{ Str::upper(Str::substr($nom, 0, 1)) }}</span>
        <span class="conv-haut">
            <strong>{{ $nom }}</strong>
            <time datetime="{{ $date->toAtomString() }}">{{ $date->isToday() ? $date->isoFormat('HH[ h ]mm') : ($date->isYesterday() ? 'Hier' : $date->isoFormat('D MMM')) }}</time>
        </span>
        <span class="conv-apercu">
            @if ($derniere->answered_at && $derniere->dernierCote() === 'ecole')
                {{ $derniere->debutDeLaReponse() }}
            @else
                Vous · {{ SchoolEnquiry::SUJETS[$derniere->topic] }}
            @endif
        </span>
        <span class="conv-etat">
            <span class="pastille-etat">@if ($close)<x-public.icone nom="acces"/>Conversation close @else{{ $derniere->etat() }}@endif</span>
            @if ($nonLu)<b class="conv-neuf"><span class="sr-only">Non lu</span></b>@endif
        </span>
        @if ($lieu)<span class="sr-only">{{ $lieu }}</span>@endif
    </a>
</li>
