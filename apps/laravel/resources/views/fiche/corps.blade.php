@use('Illuminate\Support\Arr')
{{-- La page d'une école, telle que les familles la lisent. L'aperçu de l'école inclut ce même fichier ; « racine » y mène au site public. --}}
@php
    $racine ??= '';
    $issueAnnuaire = $site->registry_source === 'meppsa' && $niveau->niveau === App\Enums\NiveauPage::Ajoutee;
    $cheminContact = $racine.'/contact/fiche/'.$numero.'/?'.Arr::query(['depuis' => 'fiche', 'sujet' => 'donnees', ...$choixPublic]);
    $choisie = !$indisponible && ($detail || $classe);
    $avecFrais = isset($rubriques['frais']) || $grille;
@endphp
<article class="fiche" data-fiche="{{ $numero }}" @if($racine !== '') data-apercu @endif data-version-page="{{ $site->page_version }}">
    @include('fiche.fil')
    @include('fiche.tete')
    @includeWhen($indisponible || $choisie, 'fiche.choix')
    @include('fiche.sections')
    <div class="cadre">
        <div class="fiche-corps">
            <div class="fiche-contenu">
                @include('fiche.cours')
                @include('fiche.renseignements')
                @include('fiche.galerie')
                @include('fiche.questions')
            </div>
            <aside>
                @include('fiche.lieu')
                @include('fiche.source')
            </aside>
        </div>
        @include('fiche.suite')
    </div>
</article>
@if($couverture || $galerie->isNotEmpty() || $actualites->isNotEmpty())@include('fiche.visionneuse')@endif
