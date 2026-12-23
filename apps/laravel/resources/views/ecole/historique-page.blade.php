@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Models\PageProposal')
@use('App\Models\ProgramProposal')
@use('App\Models\PublicationAgreement')
<x-mise-en-page :titre="'Historique de Ma page · '.$site->displayName()" :ecole="$site->institution">
    <p><a class="lien-compte" href="{{ $retourMaPage }}">← Retour à Ma page</a></p>

    <h2>Rubriques ({{ $rubriques->count() }})</h2>
    @forelse ($rubriques as $item)
        <article class="dossier">
            <p>
                <strong>{{ CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section }}</strong>
                · {{ ContenuRubrique::resume($item) }}
                · <span class="pastille-etat pastille-attente">{{ CampusSectionProposal::ETATS[$item->status] ?? $item->status }}</span>
            </p>
            <p class="indication">
                Mis à jour le {{ $item->updated_at?->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}
                @if ($item->observed_at) · Visible constaté le {{ $item->observed_at->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}@endif
            </p>
        </article>
    @empty
        <p>Aucune demande de rubrique enregistrée.</p>
    @endforelse

    <h2>Formations et groupes ({{ $formations->count() }})</h2>
    @forelse ($formations as $item)
        <article class="dossier">
            <p>
                <strong>{{ ProgramProposal::OPERATIONS[$item->operation] ?? $item->operation }}</strong>
                · {{ ProgramProposal::ETATS[$item->status] ?? $item->status }}
            </p>
        </article>
    @empty
        <p>Aucune demande sur les formations.</p>
    @endforelse

    <h2>Horaires ({{ $horaires->count() }})</h2>
    @forelse ($horaires as $item)
        <article class="dossier">
            <p>
                <strong>{{ PageProposal::libelle($item->shifts) }}</strong>
                · {{ PageProposal::ETATS[$item->status] ?? $item->status }}
            </p>
        </article>
    @empty
        <p>Aucune demande sur les horaires.</p>
    @endforelse

    <h2>Accords (téléphone et frais) ({{ $accords->count() }})</h2>
    @forelse ($accords as $item)
        <article class="dossier">
            <p>
                <strong>{{ $item->section->titre() }}</strong> · édition {{ $item->edition }}
                · {{ PublicationAgreement::LIBELLES[$item->status] ?? $item->status }}
            </p>
        </article>
    @empty
        <p>Aucun accord enregistré.</p>
    @endforelse
</x-mise-en-page>
