{{-- Premier écran : ce que la page apporte, puis retrouver son école d’un seul geste, sans script ni fenêtre. --}}
<div class="di-tete">
    <header class="cadre di-entree">
        <div class="di-promesse">
            <p class="ed-kicker">Pour les écoles et centres de formation</p>
            <h1 id="titre-ecoles">Les familles vous posent souvent les mêmes questions&nbsp;?</h1>
            <p>Partagez une seule page avec vos formations, vos horaires et vos frais.</p>
        </div>
        <div class="di-recherche">
            <form action="{{ route('annuaire') }}/" method="get" role="search" aria-label="Retrouver la page de mon école">
                <div class="capsule">
                    <label for="ecoles-q">Nom de l’établissement ou numéro de fiche
                        <span class="champ-icone">
                            <x-public.icone nom="recherche"/>
                            <input id="ecoles-q" type="search" name="q" maxlength="100" required pattern=".*\S.*" placeholder="Nom, sigle ou six chiffres" autocomplete="off" enterkeyhint="search">
                        </span>
                    </label>
                    <button class="bouton" type="submit">Retrouver mon école <x-public.icone nom="fleche"/></button>
                </div>
            </form>
            <p class="di-voir"><a class="lien-icone" href="/demo/fiche-ecole/"><x-public.icone nom="oeil"/>Voir un exemple de fiche</a></p>
            <p class="di-invite">
                <a class="lien-icone" href="{{ $espace }}"><x-public.icone nom="acces"/>Accéder à mon espace</a>
                <small>Réservé aux personnes déjà invitées par une école</small>
            </p>
        </div>
        @include('editorial.directions.exemple')
    </header>
</div>
