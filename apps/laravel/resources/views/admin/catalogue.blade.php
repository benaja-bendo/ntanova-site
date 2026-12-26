@use('App\Actions\Pilotage\ListesDuCatalogue')
@use('App\Actions\Pilotage\OuvrirDossier')
@use('App\Actions\Pilotage\RubriquesDuDossier')
@use('App\Actions\Recherche\TexteRecherche')
@use('App\Enums\Publication')
@use('App\Support\Enseignement')
{{-- Retrouver une école : un champ, quatre filtres, la liste. En ajouter une a son propre écran. --}}
@php
    $gardee = array_filter(['recherche' => $recherche]);
    $adresse = fn (array $choix): string => route('admin.catalogue.index', $gardee + $choix[1]);
    $communs = ListesDuCatalogue::FILTRES;
    $rares = ListesDuCatalogue::FILTRES_RARES;
    $actif = $filtre === [] ? null : (array_find_key($communs + $rares, fn (array $choix): bool => $choix[1] == $filtre) ?? 'plusieurs');
    $dit = implode(' · ', array_filter([isset($filtre['statut']) ? 'Pages « '.Publication::from($filtre['statut'])->libelle().' »' : null, ListesDuCatalogue::LISTES[$filtre['liste'] ?? ''] ?? null]));
    $numero = TexteRecherche::numero($recherche) !== null;
    $ajout = fn (?string $nom = null): string => route('admin.catalogue.ajouter', array_filter(['nom' => $nom]) + $venue);
@endphp
<x-mise-en-page titre="Écoles">
    <form method="get" role="search" class="trouver-ecole" action="{{ route('admin.catalogue.index') }}">
        <label for="recherche">Nom, quartier ou numéro</label>
        <div>
            <input id="recherche" type="search" name="recherche" value="{{ $recherche }}" maxlength="120" enterkeyhint="search" autocomplete="off">
            <x-ui.bouton>Chercher</x-ui.bouton>
        </div>
        @foreach ($filtre as $nom => $valeur)<input type="hidden" name="{{ $nom }}" value="{{ $valeur }}">@endforeach
    </form>
    <x-ui.filtres nom="Filtrer les écoles" tout="Toutes" :choix="array_map(fn ($choix) => $choix[0], $communs)" :$actif
        :adresses="['tout' => route('admin.catalogue.index', $gardee)] + array_map($adresse, $communs)"/>

    <div class="tete-liste">
        <h2>{{ Enseignement::nombre($sites->total(), 'lieu', 'lieux') }}</h2>
        {{-- Une liste vide porte déjà ce geste, en bouton. --}}
        @if ($sites->isNotEmpty() || $filtre)<a class="lien-compte" href="{{ $ajout() }}">Ajouter une école</a>@endif
    </div>
    @if ($dit && ($actif === 'horaires' || ! isset($communs[$actif])))<p class="indication">{{ $dit }}</p>@endif

    @if ($sites->isEmpty())
        <div class="vide vide-suite">
            @if ($filtre)
                <p><strong>Rien avec ce filtre.</strong></p>
                <p><x-ui.bouton href="{{ route('admin.catalogue.index', $gardee) }}">Chercher dans toutes les écoles</x-ui.bouton></p>
            @elseif ($recherche === '')
                <p><strong>Aucune école pour l’instant.</strong></p>
                <p><x-ui.bouton href="{{ $ajout() }}">Ajouter une école</x-ui.bouton></p>
            @else
                <p><strong>Aucune école ne porte ce {{ $numero ? 'numéro' : 'nom' }}.</strong></p>
                <p><x-ui.bouton href="{{ $ajout($numero ? null : $recherche) }}">{{ $numero ? 'Ajouter une école' : 'Ajouter « '.Str::limit($recherche, 40).' »' }}</x-ui.bouton></p>
            @endif
        </div>
    @endif
    @if ($proches)<h3>{{ count($proches) > 1 ? 'Des noms proches' : 'Un nom proche' }}</h3>@endif

    <div class="lignes-ecoles">
        @foreach ($proches ?: $sites as $site)
            @php($etat = OuvrirDossier::etatCourt($site))
            @php($absents = [...array_filter([ListesDuCatalogue::CHERCHE[$filtre['liste'] ?? ''] ?? null]), ...array_map(fn (string $cle): string => RubriquesDuDossier::MANQUES[$cle][3], $manques[$site->id] ?? [])])
            <x-ui.ligne :href="route('admin.catalogue.site', ['site' => $site] + $venue)" id="ecole-{{ $site->id }}" data-ecole>
                <strong>{{ $site->institution->name }}</strong>
                <span>{{ implode(' · ', array_filter([$site->label, implode(', ', array_unique(array_filter([$site->neighbourhood, $site->district, $site->city]))) ?: 'lieu à préciser', $site->public_number ? "nº\u{a0}".$site->public_number : null])) }}</span>
                <span class="ligne-etat"><x-ui.etat :ton="$etat['ton']">{{ $etat['libelle'] }}</x-ui.etat> @if ($absents)<span>Il manque : {{ implode(', ', $absents) }}</span>@endif</span>
            </x-ui.ligne>
        @endforeach
    </div>
    {{ $sites->links('admin.pages') }}

    <details id="filtres-rares" @if (isset($rares[$actif])) open @endif>
        <summary>Autres filtres</summary>
        <x-ui.filtres nom="Autres filtres" tout="" :choix="array_map(fn ($choix) => $choix[0], $rares)" :$actif :adresses="array_map($adresse, $rares)"/>
    </details>
</x-mise-en-page>
