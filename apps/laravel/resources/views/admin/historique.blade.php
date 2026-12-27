@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
@php
    $periode = trim(($filtres['depuis'] ? 'depuis le '.Enseignement::date($filtres['depuis']) : '').' '.($filtres['jusqua'] ? 'jusqu’au '.Enseignement::date($filtres['jusqua']) : ''));
    $dits = array_filter([$siteFiltre ? $siteFiltre->institution->name.' · '.$siteFiltre->displayName() : null, $filtres['ecole'], $filtres['personne'], $periode, $filtres['urgent'] ? 'retraits urgents' : null, $etats[$filtres['statut']] ?? null]);
    $precis = $filtres['circuit'] !== '' || $filtres['origine'] !== '' || $filtres['statut'] !== '' || $filtres['urgent'];
@endphp
<x-mise-en-page titre="Historique">
    <form class="filtrer-historique" method="post" action="{{ Place::garder(route('admin.historique.chercher')) }}" aria-label="Filtrer l’historique">
        @csrf
        <div>
            @if ($siteFiltre)
                <input type="hidden" name="site" value="{{ $siteFiltre->id }}">
            @else
                <div><x-ui.champ nom="ecole" id="h-ecole" type="search" libelle="École" :value="old('ecole', $filtres['ecole'])" maxlength="120" placeholder="Nom ou ville"/></div>
            @endif
            @if ($peutChercherPersonne)
                <div><x-ui.champ nom="personne" id="h-personne" type="search" libelle="Personne" :value="old('personne', $filtres['personne'])" maxlength="120" autocomplete="off" placeholder="Nom ou e-mail"/></div>
            @endif
            <div><x-ui.champ nom="depuis" id="h-depuis" type="date" libelle="Depuis le" :value="old('depuis', $filtres['depuis'])"/></div>
            <div><x-ui.champ nom="jusqua" id="h-jusqua" type="date" libelle="Jusqu’au" :value="old('jusqua', $filtres['jusqua'])"/></div>
        </div>
        <details class="detail-fiche" @if ($precis) open @endif>
            <summary>Choisir aussi le sujet ou l’état</summary>
            <div>
                <div>
                    <label for="h-circuit">Sujet</label>
                    <select id="h-circuit" name="circuit">
                        @foreach (['' => 'Tous', 'rubriques' => 'Informations et photos de la page', 'formations' => 'Formations et groupes', 'horaires' => 'Horaires', 'accords' => 'Accords sur un numéro ou un prix', 'premiere' => 'Page entière'] as $cle => $libelle)
                            <option value="{{ $cle }}" @selected($filtres['circuit'] === $cle)>{{ $libelle }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="h-origine">Commencé par</label>
                    <select id="h-origine" name="origine">
                        @foreach (['' => 'Tout le monde', 'ecole' => 'L’école', 'ntanova' => 'NTanova'] as $cle => $libelle)
                            <option value="{{ $cle }}" @selected($filtres['origine'] === $cle)>{{ $libelle }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="h-statut">État</label>
                    <select id="h-statut" name="statut">
                        @foreach (['' => 'Tous'] + $etats as $cle => $libelle)
                            <option value="{{ $cle }}" @selected($filtres['statut'] === $cle)>{{ $libelle }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <label><input type="checkbox" name="urgent" value="1" @checked($filtres['urgent'])> Retraits urgents seulement</label>
        </details>
        <button type="submit">Chercher</button>
    </form>

    <h2>{{ $lignes->total() === 0 ? 'Aucun changement' : Enseignement::nombre($lignes->total(), 'changement', 'changements') }}</h2>
    @if ($dits)
        <p class="choix-historique">{{ implode(' · ', $dits) }} · <a href="{{ Place::garder(route('admin.historique')) }}">Tout voir</a></p>
    @endif
    @if ($lignes->isEmpty())
        <x-ui.vide>{{ $dits || $precis ? 'Rien ne correspond à ces choix. Enlève un mot ou élargis les dates.' : 'Rien n’a encore changé sur une page.' }}</x-ui.vide>
    @else
        <ol class="liste-historique">
            @foreach ($lignes as $ligne)
                <li>
                    <p class="indication">{{ $ligne['dit'] }}</p>
                    <h3>{{ $ligne['quoi'] }} <x-ui.etat :ton="$ligne['pastille']">{{ $ligne['etat'] }}</x-ui.etat></h3>
                    @if ($ligne['site'] && ! $siteFiltre)<p>@if ($dossier)<a href="{{ route('admin.catalogue.site', $ligne['site']) }}">{{ $ligne['site']->institution?->name }} · {{ $ligne['site']->nomEtVille() }}</a>@else{{ $ligne['site']->institution?->name }} · {{ $ligne['site']->nomEtVille() }}@endif</p>@endif
                    <p>{{ $ligne['phrase'] }}</p>
                    @if ($ligne['detail'] !== '')<p>{{ $ligne['detail'] }}</p>@endif
                    @if ($ligne['sansRaison'])<p>Aucune raison n’a été écrite.</p>@elseif ($ligne['pourquoi'] !== '')<p><strong>Pourquoi :</strong> {{ $ligne['pourquoi'] }}</p>@endif
                    @if ($ligne['ouvrir'])<p><a class="lien-compte" href="{{ Place::garder($ligne['ouvrir']) }}">Ouvrir pour corriger ou retirer</a></p>@endif
                    @if ($ligne['verifier'])
                        <form method="post" action="{{ $ligne['verifier'] }}">
                            @csrf
                            <x-ui.bouton second>Vérifier maintenant</x-ui.bouton>
                        </form>
                    @endif
                </li>
            @endforeach
        </ol>
        {{ $lignes->links() }}
    @endif
</x-mise-en-page>
