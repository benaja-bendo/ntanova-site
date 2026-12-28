@props(['question'])
<div class="acces-contexte">
    <p>Votre question pour <strong>{{ $question['ecole'] }}</strong>@if ($question['libelle']) · {{ $question['libelle'] }}@endif</p>
    <p>Un compte permet de recevoir la réponse. L’école ne voit ni votre nom ni votre e-mail.</p>
</div>
