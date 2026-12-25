@use('App\Support\Enseignement')
@use('App\Support\IdentiteEcole')
{{-- Qui, où, en ligne ou non, un compte ou non, ce qui attend : tout se lit avant le reste. Aucun nom de personne ici. --}}
@php
    $nom = $site->institution->name;
    $photo = $etat['enLigne'] ? $publique['couverture'] : null;
    $lieu = array_filter([$site->label, implode(', ', array_unique(array_filter([$site->neighbourhood, $site->district, $site->city]))), $site->public_number ? 'nº '.$site->public_number : null]);
@endphp
<header class="tete-dossier">
    @if ($photo)
        <img class="tete-photo" src="{{ route('annuaire.media', [$site->public_number, $photo->public_code, 'apercu']) }}" alt="" width="128" height="96">
    @else
        @php($identite = new IdentiteEcole($site->institution))
        <span class="tete-photo" aria-hidden="true" style="background-color:{{ $identite->couleur }};color:{{ $identite->encre }}">{{ $identite->initiales }}</span>
    @endif
    <div class="tete-texte">
        <h1 @class(['nom-long' => mb_strlen($nom) > 60])>{{ $nom }}</h1>
        <p class="ligne-lieu">{{ implode(' · ', $lieu) ?: 'Lieu à préciser' }}</p>
        <p class="tete-etats">
            <x-ui.etat :ton="$etat['ton']">{{ $etat['libelle'] }}</x-ui.etat>
            {{-- La fonction mène au bloc privé, où se lit le nom. --}}
            <a class="tete-compte" href="#prive"><x-ui.etat :ton="$compte['ton']">{{ $compte['phrase'] }}</x-ui.etat></a>
            @if ($lignes->total())<x-ui.etat>{{ Enseignement::nombre($lignes->total(), 'demande à traiter', 'demandes à traiter') }}</x-ui.etat>@endif
        </p>
    </div>
    @if ($etat['enLigne'])
        <p class="tete-lien"><x-ui.bouton second :href="$site->adressePublique().'/'"><x-public.icone nom="oeil"/>Voir la page publique</x-ui.bouton></p>
    @endif
</header>
