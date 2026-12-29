<x-dates-mandat :debut="$cours->starts_at" :fin="$cours->ends_at"/>
<p>{{ $quoi ?? 'Ce que vous pouvez y faire' }}&nbsp;:</p>
<ul>
    @foreach ($cours->permissions as $droit)
        <li>{{ match ($droit) {
            'corriger' => 'Proposer une correction ou le retrait d’une note',
            'valider' => 'Accepter ou refuser les corrections et retraits proposés par un autre professeur',
            default => \App\Models\TeachingAssignment::DROITS[$droit],
        } }}</li>
    @endforeach
</ul>
