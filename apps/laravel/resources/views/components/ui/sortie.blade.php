<form method="POST" action="{{ \App\Support\Navigation\Cadre::deconnexion(request()) }}" class="sortie-espace">
    @csrf
    <button type="submit" class="secondaire" @if (config('espaces.hotes')) title="Fermer les trois espaces de ce navigateur" @endif>Se déconnecter</button>
</form>
