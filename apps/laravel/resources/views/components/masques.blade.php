{{-- Cacher un numéro ou un visage avant de publier. Le tracé demande `masques.js` ; les zones sont gravées par le serveur. --}}
@use('App\Support\AdressesEcole')
@props(['item', 'site', 'depuisFile' => false, 'suffixe' => ''])
@php
    $zones = $item->payload['masques'] ?? [];
    // Après la confirmation de l'école, les zones enregistrées ne se retirent plus.
    $acquises = $item->status === 'confirmee' ? count($zones) : 0;
@endphp
<div class="masques" data-masques data-acquises="{{ $acquises }}">
    @if (session('zones') === $item->id)
        <x-ui.message ton="succes" role="status" tabindex="-1" autofocus>Zones enregistrées : l’aperçu montre la photo telle qu’elle sera publiée. Regarde-la de nouveau.</x-ui.message>
    @endif
    <p class="indication">{{ match (count($zones)) { 0 => 'Un numéro ou un visage se lit ? Cache-le avant de publier.', 1 => 'Une zone est cachée sur cette photo.', default => count($zones).' zones sont cachées sur cette photo.' } }}</p>
    @if ($item->status === 'confirmee')
        <p class="indication">L’école a confirmé cette photo : tu peux cacher davantage, pas montrer plus.</p>
    @endif
    <noscript><p class="indication">Pour cacher une zone, active JavaScript. Le reste de cet écran fonctionne sans.</p></noscript>
    <button type="button" class="secondaire" data-ouvrir hidden>{{ $zones === [] ? 'Cacher une zone' : 'Changer les zones' }}</button>
    <div data-atelier hidden>
        <p class="indication">Trace un rectangle sur la photo. Au clavier : « Ajouter une zone », puis les flèches pour la déplacer, Maj et les flèches pour changer sa taille, Suppr pour la retirer.</p>
        <div class="masques-cadre" data-cadre>
            <img data-src="{{ AdressesEcole::rubriqueApercu($site, $item, null, 'original') }}" alt="Photo avant masquage" width="{{ $item->payload['apres']['width'] }}" height="{{ $item->payload['apres']['height'] }}" draggable="false">
        </div>
        <p role="status" class="sr-only" data-annonce></p>
        <p><button type="button" class="secondaire" data-ajouter>Ajouter une zone</button> <button type="button" class="secondaire" data-fermer>Fermer sans enregistrer</button></p>
        <form method="post" action="{{ route('admin.rubriques.masques', [$site, $item]).$suffixe }}">
            @csrf
            @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <input type="hidden" name="zones" value="{{ json_encode($zones) }}">
            <button type="submit">Enregistrer les zones</button>
        </form>
        <p class="indication" data-attente hidden>Enregistre les zones avant d’approuver ou de publier.</p>
    </div>
</div>
@once @vite('resources/js/masques.js') @endonce
