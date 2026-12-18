{{-- La recherche « Quoi ? / Où ? » de l'accueil (RechercheAccueil.astro) : un formulaire qui ouvre « Les écoles », sans script. --}}
<form class="recherche-double" action="{{ route('ecoles.index', absolute: false) }}" method="get" role="search" aria-label="Chercher une école">
    <label class="recherche-champ" for="accueil-q"><span>Quoi&nbsp;?</span><input id="accueil-q" type="search" name="q" autocomplete="off" enterkeyhint="search" placeholder="École ou formation"></label>
    <label class="recherche-champ" for="accueil-ou"><span>Où&nbsp;?</span><input id="accueil-ou" type="search" name="ou" autocomplete="off" enterkeyhint="search" placeholder="Ville, quartier"></label>
    <button class="bouton bouton-accent recherche-bouton" type="submit"><x-icone nom="loupe" />Chercher</button>
</form>
