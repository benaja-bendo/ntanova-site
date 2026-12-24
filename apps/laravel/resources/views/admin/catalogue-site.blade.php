{{-- Le dossier d'une école : qui et où, ce qui attend une décision, ce que voient les familles, puis ce qui reste privé. --}}
<x-mise-en-page :titre="$site->institution->name" :retour="$retour">
    <x-slot:entete>@include('admin.dossier.tete')</x-slot:entete>
    <div class="dossier-ecole">
        {{-- Au téléphone, le travail se lit avant la page. --}}
        <div class="dossier-travail">
            @include('admin.dossier.travail')
            @include('admin.dossier.manques')
        </div>
        <div class="dossier-public">@include('admin.dossier.familles')</div>
    </div>
    @include('admin.dossier.prive')
    @include('admin.dossier.plis')
</x-mise-en-page>
