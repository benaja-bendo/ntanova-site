@use('App\Http\Controllers\CarteController')
@use('App\Enums\NiveauPage')
@php($tuiles = CarteController::urlTuiles())
<section data-exploration data-source="/carte/ecoles.geojson?{{ Arr::query(Arr::except($criteres->valeurs,['page','ecole'])) }}" data-ecole="{{ $criteres->valeur('ecole') }}"
    data-rayon="{{ $criteres->valeur('rayon') }}" aria-label="Explorer les résultats">
    <noscript>Activez JavaScript pour la carte et les distances. Toutes les fiches sont accessibles dans la liste.</noscript>
    @foreach(NiveauPage::cases() as $niveau)<template data-pastille="{{ $niveau->value }}"><x-niveau :niveau="$niveau"/></template>@endforeach
    <p role="status" data-info></p>
    @if($carte)
        <div class="cadre-carte"><p class="carte-attente" data-carte-attente>La carte se charge. La liste, plus bas, est déjà prête.</p><div data-fond data-rues="{{ $tuiles ? 1 : 0 }}" data-tuiles="{{ $tuiles ?? '' }}" hidden></div></div>
        <p class="note">Vert · relevé sur place. Ocre · entrée à confirmer. Jaune · plusieurs sites. <a href="https://www.openstreetmap.org/copyright" rel="noreferrer">© les contributeurs d’OpenStreetMap</a></p>
        <div class="actions">
            <a class="bouton secondaire" data-zone href="{{ $criteres->lien(['cadre'=>null,'ecole'=>null]) }}" hidden>Chercher dans cette zone</a>
            <button type="button" class="bouton secondaire" data-recentrer hidden>Recentrer</button>
        </div>
        <details data-hors-carte hidden>
            <summary data-hors-carte-titre>Sites sans position sur la carte</summary>
            <ul data-hors-carte-liste></ul>
        </details>
        <div data-apercu aria-live="polite"></div>
    @endif
    <div class="actions" data-localisation hidden>
        <button type="button" class="bouton" data-gps>Utiliser ma position</button>
        <button type="button" class="bouton secondaire" data-oublier hidden>Effacer ma position</button>
        <div class="actions" data-rayons hidden role="group" aria-label="Filtrer par distance à vol d’oiseau">
            <button type="button" class="bouton secondaire" data-choix-rayon="0">Toutes distances</button>
            <button type="button" class="bouton secondaire" data-choix-rayon="1000">1 km</button>
            <button type="button" class="bouton secondaire" data-choix-rayon="3000">3 km</button>
            <button type="button" class="bouton secondaire" data-choix-rayon="10000">10 km</button>
        </div>
        <span class="note">Calcul sur cet appareil. NTanova ne reçoit pas votre position.</span>
    </div>
    <p role="status" data-distance></p>
    <div class="grille-annuaire" data-proches hidden></div>
</section>
