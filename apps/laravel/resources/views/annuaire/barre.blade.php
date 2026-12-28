@use('App\Actions\Recherche\Criteres')
@php
    $autresFiltres = count(array_intersect_key($criteres->valeurs, Criteres::FACETTES));
    $nombreFiltres = $autresFiltres + ($criteres->valeur('rayon') ? 1 : 0);
    $tris = [...($criteres->texte->mots ? ['' => 'Pertinence', 'recentes' => 'Dernières mises à jour'] : ['' => 'Dernières mises à jour']),
        'nom' => 'Nom de l’établissement', 'proches' => 'Distance'];
    $tri = isset($tris[$criteres->valeur('tri')]) ? $criteres->valeur('tri') : '';
@endphp
<div class="an-barre">
    <nav class="vues" aria-label="Afficher les résultats">
        <a href="{{ $criteres->enVue('liste', $sites->currentPage()) }}" data-vers-liste @if(!$carte) aria-current="true" @endif><x-public.icone nom="liste"/>Liste</a>
        <a href="{{ $criteres->enVue('carte', $sites->currentPage()) }}" data-vers-carte @if($carte) aria-current="true" @endif><x-public.icone nom="carte"/>Carte</a>
    </nav>
    <a class="bouton secondaire ouvrir-filtres" href="#filtres"><x-public.icone nom="filtre"/>Filtres <span data-autres-filtres="{{ $autresFiltres }}">{{ $nombreFiltres ? '('.$nombreFiltres.')' : '' }}</span></a>
    <a class="lien-icone pres-de-moi" href="{{ $criteres->affiner(['tri'=>'proches']) }}"><x-public.icone nom="position"/>Près de moi</a>
    <details class="tri">
        <summary><span class="tri-mot">Trier par</span> {{ $tris[$tri] }}<x-public.icone nom="chevron"/></summary>
        <div>
            @foreach($tris as $code => $libelle)
                <a href="{{ $criteres->affiner(['tri'=>$code]) }}" @if((string)$code===$tri) aria-current="true" @endif>{{ $libelle }}</a>
            @endforeach
        </div>
    </details>
</div>
