@use('App\Models\SchoolEnquiry')
@use('App\Support\AdressesEcole')
{{-- La question vue par l'école. La personne qui écrit la lit dans sa messagerie. --}}
@php
    $sujet = SchoolEnquiry::SUJETS[$message->topic];
    $titre = $message->context_label ? 'Question : '.$message->context_label : 'Question sur votre école';
    // Chacun lit ses propres messages à droite, comme dans une conversation.
    $fil = collect([['visiteur', $message->question, $message->consented_at]])
        ->when($message->answered_at, fn ($f) => $f->push(['ecole', $message->answer, $message->answered_at]))
        ->concat($message->messages->map(fn ($suivi) => [$suivi->sender_side, $suivi->body, $suivi->created_at]));
@endphp
<x-mise-en-page :mandat="$mandat" :titre="$titre" :ecole="$mandat->institution"
    :retour="['adresse' => AdressesEcole::questions($mandat), 'libelle' => 'Toutes les questions']">
    <p class="objet-fil">
        @if (! $mandat->campus_id)<strong>{{ $message->destination }}</strong>@endif
        @if ($message->context_label)
            <span>
                {{ ['groupe' => 'Groupe demandé', 'classe' => 'Classe demandée'][$message->context_kind] ?? 'Formation demandée' }}&nbsp;: <strong>{{ $message->context_label }}</strong>@if (! empty($message->context_snapshot['horaire'])) · {{ $message->context_snapshot['horaire'] }}@endif
            </span>
        @endif
        <span>Sujet&nbsp;: {{ $sujet }}</span>
    </p>
    <ol class="fil-messages" aria-label="Conversation">
        @foreach ($fil as [$cote, $texte, $date])
            <li @class(['message-fil', 'message-fil-moi' => $cote === 'ecole'])>
                <p class="message-fil-qui">
                    <strong>{{ $cote === 'ecole' ? 'Votre école' : 'La personne qui écrit' }}</strong>
                    <time datetime="{{ $date->toAtomString() }}">{{ $date->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [à] HH[ h ]mm') }}</time>
                </p>
                <p class="whitespace-pre-line">{{ $texte }}</p>
            </li>
        @endforeach
    </ol>

    @include('dialogue.repondre')
</x-mise-en-page>
