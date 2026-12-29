{{-- Le dossier d'une école : pilotage haut niveau (droits, validations, synthèse lecture seule et session d'intervention). --}}
<x-mise-en-page :titre="$site->institution->name" :retour="$retour" :alerte-en-tete="(bool) $ouverte">
    <x-slot:entete>@include('admin.dossier.tete')</x-slot:entete>
    @include('admin.dossier.options')
    <div class="dossier-ecole">
        {{-- Au téléphone, le travail et les validations se lisent avant la synthèse publique. --}}
        <div class="dossier-travail">
            @include('admin.dossier.travail')
            @include('admin.dossier.manques')
        </div>
        <div class="dossier-public">@include('admin.dossier.familles')</div>
    </div>
    @include('admin.dossier.prive')
    @include('admin.dossier.plis')
</x-mise-en-page>
