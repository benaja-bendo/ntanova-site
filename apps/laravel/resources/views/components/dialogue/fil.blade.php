@use('App\Models\SchoolEnquiry')
@props(['questions', 'retours', 'nouveau' => null, 'pour' => 'visiteur'])
{{-- Toutes les paroles d'une école, dans l'ordre : un repère quand le jour ou le motif change. --}}
@php
    $lieu = fn ($date) => $date->copy()->timezone('Africa/Brazzaville');
    $bulles = $questions->flatMap(fn (SchoolEnquiry $q) => collect([[$q, 'visiteur', $q->question, $q->consented_at]])
        ->when($q->answered_at, fn ($c) => $c->push([$q, 'ecole', $q->answer, $q->answered_at]))
        ->concat($q->messages->map(fn ($m) => [$q, $m->sender_side, $m->body, $m->created_at])))
        ->sortBy(fn (array $bulle) => $bulle[3]->getTimestamp())->values();
    $jourDe = function ($date) use ($lieu): string {
        $d = $lieu($date);

        return $d->isToday() ? 'Aujourd’hui' : ($d->isYesterday() ? 'Hier' : $d->isoFormat($d->isCurrentYear() ? 'Do MMMM' : 'Do MMMM YYYY'));
    };
    $fin = fn (SchoolEnquiry $q) => match (true) {
        $q->withdrawn_at !== null => 'Question retirée le '.$lieu($q->withdrawn_at)->isoFormat('Do MMMM YYYY').'. Cet échange reste dans votre compte.',
        $q->closed_at === null => null,
        $pour === 'ecole' => match (true) {
            $q->abuse_reported_at !== null => 'Signalée à NTanova et terminée le ',
            $q->closed_by === $q->user_id => 'La personne a clos la conversation le ',
            default => 'Votre école a terminé la conversation le ',
        }.$lieu($q->closed_at)->isoFormat('Do MMMM YYYY'),
        default => match (true) {
            $q->closed_by === $q->user_id => 'Vous avez clos la conversation le ',
            $q->closed_by !== null => 'L’école a terminé l’échange le ',
            default => 'Échange clos le ',
        }.$lieu($q->closed_at)->isoFormat('Do MMMM YYYY'),
    };
    $premierNouveau = $nouveau === null ? false : $bulles->search(fn (array $bulle) => $bulle[1] !== $pour && $bulle[3]->getTimestamp() >= $nouveau->getTimestamp());
    // Une clôture commune à plusieurs questions ne s'écrit qu'une fois, après la dernière parole concernée.
    $fins = $bulles->mapWithKeys(fn (array $bulle, int $i) => [(string) $fin($bulle[0]) => $i])->forget('')->flip();
    $jourPrecedent = $motifPrecedent = null;
@endphp
<ol class="fil-messages" aria-label="Conversation">
    @foreach ($bulles as $i => [$question, $cote, $texte, $date])
        @php
            $jour = $jourDe($date);
            $motif = $question->topic.'|'.$question->context_label;
        @endphp
        @if ($jour !== $jourPrecedent)
            <li class="conv-jour"><span>{{ $jour }}</span></li>
        @endif
        @if ($i === $premierNouveau)
            <li class="conv-nouveaux"><span>Nouveau</span></li>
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
        <li @class(['message-fil', 'message-fil-moi' => $cote === $pour])>
            <span class="sr-only">{{ $pour === 'ecole' ? ($cote === 'ecole' ? 'Votre école' : 'La personne qui écrit') : ($cote === 'ecole' ? 'L’école' : 'Vous') }} :</span>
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
    @if ($pour !== 'ecole' && $derniere && $derniere[1] !== 'ecole' && ! $derniere[0]->estClos())
        <li class="conv-note conv-note-moi">En attente de réponse · aucun délai garanti</li>
    @endif
</ol>
