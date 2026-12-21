@use('App\Http\Controllers\CarteController')
<section data-exploration data-source="/carte/ecoles.geojson?{{ Arr::query(Arr::except($criteres->valeurs,['page','ecole'])) }}" data-ecole="{{ $criteres->valeur('ecole') }}"
    data-rayon="{{ $criteres->valeur('rayon') }}" aria-label="Explorer les résultats">
    <noscript>Activez JavaScript pour la carte et les distances. Toutes les fiches sont accessibles dans la liste.</noscript>
    <p role="status" data-info></p>
    @if($carte)
        <div class="cadre-carte"><div data-fond data-rues="{{ Storage::disk('local')->exists(CarteController::TUILES) ? 1 : 0 }}" hidden></div></div>
        <p class="note">Vert · relevé sur place. Ocre · entrée à confirmer. Jaune · plusieurs sites. <a href="https://www.openstreetmap.org/copyright" rel="noreferrer">© OpenStreetMap</a></p>
        <div data-apercu aria-live="polite"></div>
        <div class="actions">
            <a class="bouton secondaire" data-zone href="{{ $criteres->lien(['cadre'=>null,'ecole'=>null]) }}" hidden>Chercher dans cette zone</a>
            <button type="button" class="bouton secondaire" data-recentrer hidden>Recentrer</button>
        </div>
    @endif
    <div class="actions" data-localisation hidden>
        <button type="button" class="bouton" data-gps>Utiliser ma position</button>
        <button type="button" class="bouton secondaire" data-oublier hidden>Effacer ma position</button>
        <span class="note">Calcul sur cet appareil. NTanova ne reçoit pas votre position.</span>
    </div>
    <p role="status" data-distance></p>
    <div class="grille-annuaire" data-proches hidden></div>
</section>
