<p>Du {{ $autorisation->starts_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }} au {{ $autorisation->ends_at->copy()->timezone('Africa/Brazzaville')->subDay()->translatedFormat('j F Y') }} inclus.</p>
<p>Sans nouvelle vérification, l’accès s’arrête le {{ $autorisation->review_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }} à minuit.</p>
<ul>
    @foreach ($autorisation->permissions as $droit)
        <li>{{ \App\Models\FamilyAuthorization::DROITS[$droit] }}</li>
    @endforeach
</ul>
