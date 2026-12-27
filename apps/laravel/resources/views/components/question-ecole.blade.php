@props(['message', 'mandat' => null, 'lieu' => true])
@php
    if ($mandat) {
        [$libelleEtat, $classePastille] = match (true) {
            $message->abuse_reported_at !== null => ['Clos · abus signalé', 'pastille-urgent'],
            $message->closed_at !== null => ['Clos', 'pastille-incomplet'],
            $message->answered_at === null => ['À traiter', 'pastille-attente'],
            $message->dernierCote() === 'visiteur' => ['Autre question à traiter', 'pastille-attente'],
            default => ['Réponse envoyée', 'pastille-publie'],
        };
    } else {
        [$libelleEtat, $classePastille] = match (true) {
            $message->withdrawn_at !== null => ['Question retirée', 'pastille-incomplet'],
            $message->abuse_reported_at !== null => ['Clos · signalé', 'pastille-urgent'],
            $message->closed_at !== null => ['Clos', 'pastille-incomplet'],
            $message->answered_at === null => ['En attente de réponse', 'pastille-attente'],
            $message->dernierCote() === 'visiteur' => ['Autre question en attente', 'pastille-attente'],
            default => ['Réponse reçue', 'pastille-publie'],
        };
    }

    $estClos = $message->estClos();
    $nonLu = $mandat ? $message->estNonLuPourEcole() : $message->estNonLuPourVisiteur();
    $nbEchanges = 1 + ($message->answered_at ? 1 : 0) + $message->nombreSuivis();
    $dateEnvoi = $message->consented_at->copy()->timezone('Africa/Brazzaville');
    $dernierSuivi = $message->relationLoaded('messages') ? $message->messages->last()?->created_at : null;
    $dateDernier = $dernierSuivi ?? $message->answered_at ?? $message->consented_at;
    $dateDernierLocale = $dateDernier->copy()->timezone('Africa/Brazzaville');
@endphp
<a @class(['choix', 'choix-fil', 'choix-fil-clos' => $estClos]) href="{{ $mandat ? \App\Support\AdressesEcole::question($mandat, $message) : route('dialogue.lire', $message) }}">
    <span class="choix-fil-haut">
        <strong>{{ \App\Models\SchoolEnquiry::SUJETS[$message->topic] }}@if ($message->context_label) · {{ $message->context_label }}@endif</strong>
        <span>
            @if ($nonLu)
                <x-ui.etat ton="urgent">Non lu</x-ui.etat>
            @endif
            <x-ui.etat :ton="$classePastille">{{ $libelleEtat }}</x-ui.etat>
        </span>
    </span>
    @if ($lieu)<span class="choix-fil-lieu">{{ $message->destination }}</span>@endif
    <span class="choix-fil-meta">
        Envoyé le <time datetime="{{ $message->consented_at->toAtomString() }}">{{ $dateEnvoi->isoFormat('Do MMMM YYYY [à] HH[ h ]mm') }}</time>
        @if ($nbEchanges > 1)
            · {{ $nbEchanges }} messages
            @if (! $dateDernierLocale->equalTo($dateEnvoi))
                · dernier {{ $dateDernierLocale->isSameDay($dateEnvoi) ? 'à '.$dateDernierLocale->translatedFormat('H \h i') : 'le '.$dateDernierLocale->isoFormat('Do MMMM YYYY [à] HH[ h ]mm') }}
            @endif
        @endif
    </span>
</a>
