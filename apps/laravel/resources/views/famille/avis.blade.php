<x-mise-en-page :titre="$type === 'resultats' ? ($element->withdrawn_at ? 'Note retirée' : 'Résultat communiqué') : 'Appel du cours'" :retour="['adresse' => route('famille.enfant', $lien), 'libelle' => 'Avis de cet enfant']">
    <x-essai-scolaire/>
    <h2>{{ $lien->inscription->dossier->alias }}</h2>
    <p>{{ $lien->campus->institution->name }} · {{ $lien->campus->displayName() }} · {{ $lien->school_year }}</p>
    <p>{{ $element->subject }}{{ $element->classeDAvant($lien->inscription) }}</p>
    @if ($type==='resultats' && $element->withdrawn_at)
        <p>Retrait par l’école le {{ $element->withdrawn_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.</p>
        <p>Cette note publiée par erreur ne compte pas. Vous n’avez rien à faire.</p>
    @elseif ($type==='resultats')
        <p>Évaluation fictive · <strong>{{ $element->score }}/20</strong></p>
    @else
        <p>{{ $element->lesson_on->isoFormat('Do MMMM YYYY') }} · <strong>{{ $element->present?'Présent':'Absent' }}</strong></p>
    @endif
</x-mise-en-page>
