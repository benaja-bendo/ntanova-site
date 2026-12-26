<form method="POST" action="{{ \App\Support\Navigation\Cadre::deconnexion(request()) }}" class="sortie-espace"
    data-jour="{{ now('Africa/Brazzaville')->toDateString() }}" data-seance="{{ substr(hash_hmac('sha256', session()->getId(), config('app.key')), 0, 16) }}">
    @csrf
    <button type="submit" class="secondaire" @if (config('espaces.hotes')) title="Fermer les trois espaces de ce navigateur" @endif>Se déconnecter</button>
</form>
{{-- Un appel non enregistré ne survit ni au jour ni à la connexion : chaque page privée y veille. --}}
@once
    @vite('resources/js/appel.js')
@endonce
