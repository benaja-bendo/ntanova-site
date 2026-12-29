@use('App\Models\SchoolEnquiry')
@props(['questions', 'retours'])
{{-- Toutes les paroles d'une école, dans l'ordre : un repère quand le jour ou le motif change. --}}
@php
    $lieu = fn ($date) => $date->copy()->timezone('Africa/Brazzaville');
    $bulles = $questions->flatMap(fn (SchoolEnquiry $q) => collect([[$q, 'visiteur', $q->question, $q->consented_at]])
        ->when($q->answered_at, fn ($c) => $c->push([$q, 'ecole', $q->answer, $q->answered_at]))
        ->concat($q->messages->map(fn ($m) => [$q, $m->sender_side, $m->body, $m->created_at])))
        ->sortBy(fn (array $bulle) => $bulle[3]->getTimestamp())->values();
    $fin = fn (SchoolEnquiry $q) => match (true) {
        $q->withdrawn_at !== null => 'Question retirée le '.$lieu($q->withdrawn_at)->isoFormat('Do MMMM YYYY').'. Cet échange reste dans votre compte.',
        $q->closed_at !== null => 'Échange clos le '.$lieu($q->closed_at)->isoFormat('Do MMMM YYYY'),
        default => null,
    };
    // Une clôture commune à plusieurs questions ne s'écrit qu'une fois, après la dernière parole concernée.
    $fins = $bulles->mapWithKeys(fn (array $bulle, int $i) => [(string) $fin($bulle[0]) => $i])->forget('')->flip();
    $jourPrecedent = $motifPrecedent = null;
@endphp
<ol class="fil-messages" aria-label="Conversation">
    @foreach ($bulles as $i => [$question, $cote, $texte, $date])
        @php
            $jour = $lieu($date)->isoFormat('Do MMMM YYYY');
            $motif = $question->topic.'|'.$question->context_label;
        @endphp
        @if ($jour !== $jourPrecedent)
            <li class="conv-jour"><span>{{ $jour }}</span></li>
        @endif
        @if ($motif !== $motifPrecedent)
            <li class="conv-motif">
                <strong>{{ SchoolEnquiry::SUJETS[$question->topic] }}</strong>
                @if ($question->context_label)
                    <span>{{ ['groupe' => 'Groupe demandé', 'classe' => 'Classe demandée'][$question->context_kind] ?? 'Formation demandée' }}&nbsp;: <strong>{{ $question->context_label }}</strong>@if (! empty($question->context_snapshot['horaire'])) · {{ $question->context_snapshot['horaire'] }}@endif</span>
                @endif
                @if (! empty($retours[$question->id]['alerte']))
                    <span class="conv-alerte" role="status">{{ $retours[$question->id]['alerte'] }}</span>
                @endif
            </li>
        @endif
        <li @class(['message-fil', 'message-fil-moi' => $cote !== 'ecole'])>
            <span class="sr-only">{{ $cote === 'ecole' ? 'L’école' : 'Vous' }} :</span>
            <p class="whitespace-pre-line">{{ $texte }}</p>
            <time datetime="{{ $date->toAtomString() }}">{{ $lieu($date)->isoFormat('HH[ h ]mm') }}</time>
        </li>
        @if ($fins->has($i))
            <li class="conv-note">{{ $fins[$i] }}</li>
        @endif
        @php
            [$jourPrecedent, $motifPrecedent] = [$jour, $motif];
        @endphp
    @endforeach
    @php
        $derniere = $bulles->last();
    @endphp
    @if ($derniere && $derniere[1] !== 'ecole' && ! $derniere[0]->estClos())
        <li class="conv-note conv-note-moi">En attente de réponse</li>
    @endif
</ol>
