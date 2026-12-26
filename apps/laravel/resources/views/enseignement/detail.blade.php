<x-dates-mandat :debut="$cours->starts_at" :fin="$cours->ends_at"/>
<p>{{ $quoi ?? 'Ce que vous pouvez y faire' }}&nbsp;:</p>
<ul>
    @foreach ($cours->permissions as $droit)
        <li>{{ \App\Models\TeachingAssignment::DROITS[$droit] }}</li>
    @endforeach
</ul>
