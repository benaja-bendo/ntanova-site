@use('App\Http\Controllers\CarteController')
@use('App\Enums\NiveauPage')
@php($tuiles = CarteController::urlTuiles())
<section class="exploration" data-exploration data-source="/carte/ecoles.geojson?{{ Arr::query(Arr::except($criteres->valeurs,['page','ecole'])) }}" data-ecole="{{ $criteres->valeur('ecole') }}" aria-label="Explorer les résultats">
    <noscript>Activez JavaScript pour la carte et les distances. Toutes les fiches sont accessibles dans la liste.</noscript>
    @foreach(NiveauPage::cases() as $niveau)<template data-pastille="{{ $niveau->value }}"><x-niveau :niveau="$niveau" compact/></template>@endforeach
    @foreach(['ecole','superieur','metier','neutre'] as $type)<template data-embleme="{{ $type }}"><x-public.embleme :type="$type"/></template>@endforeach
    @foreach(['fermer','liste','fleche'] as $picto)<template data-trace="{{ $picto }}"><x-public.icone :nom="$picto"/></template>@endforeach
    <p role="status" class="an-bilan" data-info></p>
    @if($carte)
        <div class="carte-et-apercu" id="carte">
            <div class="cadre-carte">
                <p class="carte-attente" data-carte-attente>La carte se charge. La liste, plus bas, est déjà prête.</p>
                <div data-fond data-rues="{{ $tuiles ? 1 : 0 }}" data-tuiles="{{ $tuiles ?? '' }}" hidden></div>
            </div>
            <div class="apercu" data-apercu role="region" aria-label="École choisie sur la carte" aria-live="polite" tabindex="-1" hidden></div>
        </div>
        <details data-hors-carte hidden>
            <summary data-hors-carte-titre>Sans point, dans la liste seulement</summary>
            <ul data-hors-carte-liste></ul>
        </details>
        <div class="actions carte-gestes">
            <a class="bouton secondaire" data-zone href="{{ $criteres->affiner(['cadre'=>null]) }}" hidden><x-public.icone nom="recherche"/>Chercher ici</a>
            <button type="button" class="lien-icone" data-recentrer hidden>Recentrer</button>
        </div>
        <p class="note legende-carte">Vert · relevé sur place. Ocre · entrée à confirmer. Jaune · plusieurs sites. <a href="https://www.openstreetmap.org/copyright" rel="noreferrer">© les contributeurs d’OpenStreetMap</a></p>
    @endif
    <div class="actions" data-localisation hidden>
        <button type="button" class="bouton secondaire" data-gps><x-public.icone nom="position"/>Utiliser ma position</button>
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
    <div class="lignes-ecoles" data-proches hidden></div>
</section>
