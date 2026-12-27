@use('App\Actions\Ecoles\SimulerOperationStructurelle')
@use('App\Enums\Publication')
@use('App\Support\Enseignement')
@use('App\Support\MotsDuDossier')
@php
    $autres = array_filter($diagnostic['manques'], fn (array $manque): bool => ! in_array($manque['cle'], ['telephone', 'frais', 'photos', 'direction'], true));
    $simule = request()->hasAny(['sim_operation', 'sim_recherche']) || in_array(old('formulaire'), ['deplacer', 'annuler-deplacement', 'fusionner', 'annuler-fusion'], true);
    // Le formulaire garde d'où l'on vient.
    $visibilite = ! in_array('publier', $gestes, true) ? null : match (true) {
        $etat['enLigne'] => 'retirer',
        // Quand rien n'attend, le bloc du haut porte déjà ce geste.
        $site->publication === Publication::Retiree && $ouverte !== null && ($blocage['nature'] ?? null) !== 'desaccord' => 'reprendre',
        default => null,
    };
    $origine = array_filter(array_map(fn (string $paire): array => array_map(urldecode(...), explode('=', $paire, 2)), array_filter(explode('&', $ici->venue))));
@endphp
<details class="dossier pli-dossier">
    <summary>Historique · Ce qui a changé, quand et par qui</summary>
    @if ($changements->isEmpty())
        <p>Aucun changement noté pour cette école.</p>
    @else
        <ul>
            @foreach ($changements as $changement)
                <li><strong>{{ $changement['quoi'] }}</strong> · {{ $changement['etat'] }}<br>{{ $changement['dit'] }}. {{ $changement['phrase'] }}@if ($changement['detail'] !== '')<br>{{ $changement['detail'] }}@endif @if ($changement['sansRaison'])<br>Aucune raison n’a été écrite.@elseif ($changement['pourquoi'] !== '')<br>Pourquoi : {{ $changement['pourquoi'] }}@endif</li>
            @endforeach
        </ul>
    @endif
    @if (array_intersect(['relire', 'publier'], $gestes))
        <p><a class="lien-compte" href="{{ $ici->sur(route('admin.historique', ['site' => $site->id])) }}">Voir tout l’historique de cette école</a></p>
    @endif
    @if ($autres)
        <h3>Autres renseignements absents</h3>
        <ul>
            @foreach ($autres as $manque)
                <li><strong>{{ $manque['libelle'] }}</strong><br>{{ $manque['conseil'] }}</li>
            @endforeach
        </ul>
    @endif
</details>

<details class="dossier pli-dossier" @if ($simule || ($visibilite && old('geste_page') === $visibilite)) open @endif>
    <summary>Gestes rares · {{ ['retirer' => 'Retirer la page, déplacer ce lieu', 'reprendre' => 'Reprendre la page, déplacer ce lieu'][$visibilite] ?? 'Déplacer ce lieu' }}{{ match (true) { $deplacement['retour'] !== null => ', annuler un déplacement', $fusion['retour'] !== null => ', annuler une fusion', default => ', ranger un doublon' } }}</summary>
    @if ($visibilite)
        <h3>{{ $visibilite === 'retirer' ? 'Retirer la page de cette école' : 'Reprendre la page en brouillon' }}</h3>
        @include('admin.dossier.visibilite', ['mode' => $visibilite, 'second' => true])
    @endif
    @if ($etat['enLigne'] && in_array('relire', $gestes, true))
        <ul><li><a href="{{ $ici->sur(route('admin.rubriques.ma-page', $site)) }}">Masquer d’urgence une photo ou un numéro</a></li></ul>
    @endif
    @if ($deplacement['retour'])
        @include('admin.dossier.retour-deplacement', $deplacement['retour'])
    @endif
    @if ($fusion['retour'])
        @include('admin.dossier.retour-fusion', $fusion['retour'])
    @endif
    <div id="simulation-structurelle">
        <h3>Déplacer ce lieu, ranger un doublon, ou simuler une séparation</h3>
        <p class="indication">Tu lis d’abord ce que l’opération toucherait. Rien n’est modifié ici.</p>
        <form method="get" action="{{ route('admin.catalogue.site', $site) }}#simulation-structurelle">
            @foreach ($origine as [$nom, $valeur])
                <input type="hidden" name="{{ $nom }}" value="{{ $valeur }}">
            @endforeach
            <label for="sim-op">Opération à simuler</label>
            <select id="sim-op" name="sim_operation">
                <option value="">Choisir une opération</option>
                @foreach (SimulerOperationStructurelle::OPERATIONS as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($simOperation === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <label for="sim-q">Chercher l’école visée</label>
            <input id="sim-q" type="search" name="sim_recherche" value="{{ $simRecherche }}" placeholder="Nom ou ville">
            <label for="sim-ecole">École d’arrivée (pour déplacer ce lieu)</label>
            <select id="sim-ecole" name="sim_cible_ecole">
                <option value="">Aucun</option>
                @foreach ($ciblesEcoles as $ecole)
                    <option value="{{ $ecole->id }}" @selected(request('sim_cible_ecole') === $ecole->id)>{{ $ecole->name }}</option>
                @endforeach
            </select>
            <label for="sim-site">Fiche qui reste (pour ranger un doublon)</label>
            <select id="sim-site" name="sim_cible_site">
                <option value="">Aucun</option>
                @foreach ($ciblesSites as $cible)
                    <option value="{{ $cible->id }}" @selected(request('sim_cible_site') === $cible->id)>{{ $cible->institution->name }} · {{ $cible->displayName() }} ({{ $cible->publication->libelle() }}@if ($cible->public_number), nº {{ $cible->public_number }}@endif)</option>
                @endforeach
            </select>
            <x-ui.bouton second>Simuler sans rien changer</x-ui.bouton>
        </form>
        @if ($simulation)
            <article class="dossier">
                <h4><strong>{{ $simulation['libelle'] }}</strong></h4>
                <p><strong>Simulation seule — aucune donnée modifiée.</strong></p>
                @if ($deplacement['arrivee'])@include('admin.dossier.deux-ecoles', $deplacement)@endif
                <p>{{ $simulation['adresses']['effet_adresse'] ?? 'L’adresse de la page ne changerait pas.' }}</p>
                <ul>
                    @foreach (array_filter($simulation['objets_touches']) as $cle => $nombre)
                        <li>{{ MotsDuDossier::effet($cle) }} : <strong>{{ $nombre }}</strong></li>
                    @endforeach
                </ul>
                @if ($fusion['reste'])@include('admin.dossier.fusionner', $fusion)@endif
                @if ($simulation['risques'] !== [])
                    <h4><strong>{{ match (true) { $deplacement['arrivee'] !== null => 'Ce qui bloque le déplacement', $fusion['reste'] !== null => 'Ce qui empêche de réunir ces fiches', default => 'À trancher avant de le faire' } }}</strong></h4>
                    <ul>@foreach ($simulation['risques'] as $risque)<li>{{ $risque }}</li>@endforeach</ul>
                @elseif (! $fusion['reste'])
                    <p>Rien ne s’y oppose aujourd’hui.</p>
                    @if ($deplacement['arrivee'])@include('admin.dossier.deplacer', $deplacement)@endif
                @endif
            </article>
        @endif
    </div>
</details>
