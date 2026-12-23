<p>Du {{ $autorisation->starts_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }} au {{ $autorisation->ends_at->copy()->timezone('Africa/Brazzaville')->subDay()->isoFormat('Do MMMM YYYY') }} inclus.</p>
<p>Sans nouvelle vérification, l’accès s’arrête le {{ $autorisation->review_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }} à minuit.</p>
<ul>
    @foreach ($autorisation->permissions as $droit)
        <li>{{ \App\Models\FamilyAuthorization::DROITS[$droit] }}</li>
    @endforeach
</ul>
