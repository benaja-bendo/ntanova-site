@use('App\Support\Demandes\Place')
@use('App\Actions\Ecoles\FusionnerBrouillons')
@use('App\Actions\Pilotage\MesuresDePilotage')
@use('App\Support\Enseignement')
<x-mise-en-page titre="Relevés acceptés" :retour="Place::versATraiter()">
    <div class="tete-liste"><h2>{{ Enseignement::nombre($releves->total(), 'relevé', 'relevés') }} depuis le {{ Enseignement::date(MesuresDePilotage::debut()) }}</h2></div>
    @if ($releves->isEmpty())
        <x-ui.vide>Aucun relevé accepté ces 7 derniers jours.</x-ui.vide>
    @endif
    <div class="lignes-ecoles">
        @foreach ($releves as $releve)
            <x-ui.ligne href="{{ route('admin.catalogue.site', $releve->campus_id) }}">
                <strong>{{ $releve->school_name }}</strong>
                <span>{{ $releve->campus ? FusionnerBrouillons::nommer($releve->campus) : 'Lieu à préciser' }}</span>
                <span>Accepté le {{ Enseignement::date($releve->accepte_le) }} · {{ $releve->geste === 'rattacher' ? 'Fiche déjà connue' : 'Nouveau lieu' }}</span>
            </x-ui.ligne>
        @endforeach
    </div>
    {{ $releves->links('admin.pages') }}
</x-mise-en-page>
