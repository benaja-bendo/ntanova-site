<x-mise-en-page :titre="$type==='resultats'?'Résultat communiqué':'Appel du cours'">
    <p><a href="{{ route('famille.enfant',$lien) }}">Revenir aux avis de cet enfant</a></p>
    <x-essai-scolaire/>
    <h2>{{ $lien->inscription->dossier->alias }}</h2>
    <p>{{ $lien->campus->institution->name }} · {{ $lien->campus->displayName() }} · {{ $lien->school_year }}</p>
    <p>{{ $element->subject }}{{ $element->classeDAvant($lien->inscription) }}</p>
    @if ($type==='resultats')
        <p>Évaluation fictive · <strong>{{ $element->score }}/20</strong></p>
    @else
        <p>{{ $element->lesson_on->isoFormat('Do MMMM YYYY') }} · <strong>{{ $element->present?'Présent':'Absent' }}</strong></p>
    @endif
</x-mise-en-page>
