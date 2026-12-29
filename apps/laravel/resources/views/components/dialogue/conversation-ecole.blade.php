@use('App\Models\SchoolEnquiry')
@use('App\Support\AdressesEcole')
@props(['conversation', 'mandat', 'lieu' => false, 'ouverte' => false, 'voir' => null])
{{-- Une ligne de la boîte de l'école : le motif, la date, où l'échange en est. Ni nom, ni texte de la question. --}}
@php
    $derniere = $conversation['questions']->first();
    $close = $conversation['groupe'] === 'Échanges terminés';
    $adresse = AdressesEcole::question($mandat, $derniere);
    $adresse .= $voir ? (str_contains($adresse, '?') ? '&' : '?').'voir='.$voir : '';
    $nonLu = $conversation['questions']->contains(fn ($q) => $q->estNonLuPourEcole());
    $date = $derniere->dateDernierMessage()->copy()->timezone('Africa/Brazzaville');
    $etat = match (true) {
        $conversation['questions']->contains(fn ($q) => $q->abuse_reported_at !== null) => 'Abus signalé',
        $close => 'Conversation terminée',
        $conversation['groupe'] === 'À répondre' => 'Attend votre réponse',
        default => 'Réponse envoyée',
    };
@endphp
<li>
    <a @class(['conv', 'choix-conv', 'conv-non-lue' => $nonLu, 'conv-close' => $close, 'conv-attend' => $conversation['groupe'] === 'À répondre']) href="{{ $adresse }}" @if ($ouverte) aria-current="true" @endif>
        <span class="conv-haut">
            <strong>{{ SchoolEnquiry::SUJETS[$derniere->topic] }}@if ($derniere->context_label) · {{ $derniere->context_label }}@endif</strong>
            <time datetime="{{ $date->toAtomString() }}">{{ $date->isToday() ? $date->isoFormat('HH[ h ]mm') : ($date->isYesterday() ? 'Hier' : $date->isoFormat('D MMM')) }}</time>
        </span>
        @if ($lieu)<span class="conv-apercu">{{ $derniere->destination }}</span>@endif
        <span class="conv-etat">
            <span class="pastille-etat">@if ($close)<x-public.icone nom="acces"/>@endif{{ $etat }}</span>
            @if ($nonLu)<b class="conv-neuf"><span class="sr-only">Non lu</span></b>@endif
        </span>
    </a>
</li>
