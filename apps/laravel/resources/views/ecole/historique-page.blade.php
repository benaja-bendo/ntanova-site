@use('App\Actions\Formations\ElementFormation')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Models\PageProposal')
<x-mise-en-page :mandat="$mandat" :titre="'Historique de Ma page · '.$site->displayName()" :ecole="$site->institution">
    <p><a class="lien-compte" href="{{ $retourMaPage }}">← Retour à Ma page</a></p>

    <h2>Rubriques ({{ $rubriques->count() }})</h2>
    @forelse ($rubriques as $item)
        <article class="dossier">
            <p>
                <strong>{{ CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section }}</strong>
                · {{ ContenuRubrique::detail($item) }}
                · <x-ui.etat :ton="$item->pastille()">{{ $item->etat(true) }}</x-ui.etat>
            </p>
            <p class="indication">
                Mis à jour le {{ $item->updated_at?->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}
            </p>
        </article>
    @empty
        <x-ui.vide>Aucune demande de rubrique enregistrée.</x-ui.vide>
    @endforelse

    <h2>Formations et groupes ({{ $formations->count() }})</h2>
    @forelse ($formations as $item)
        <article class="dossier">
            <p>
                <strong>{{ ElementFormation::resume($item) }}</strong>
                · <x-ui.etat :ton="$item->pastille()">{{ $item->etat(true) }}</x-ui.etat>
            </p>
        </article>
    @empty
        <x-ui.vide>Aucune demande sur les formations.</x-ui.vide>
    @endforelse

    <h2>Horaires ({{ $horaires->count() }})</h2>
    @forelse ($horaires as $item)
        <article class="dossier">
            <p>
                <strong>{{ PageProposal::libelle($item->shifts) }}</strong>
                · <x-ui.etat :ton="$item->pastille()">{{ $item->etat(true) }}</x-ui.etat>
            </p>
        </article>
    @empty
        <x-ui.vide>Aucune demande sur les horaires.</x-ui.vide>
    @endforelse

    <h2>Accords (téléphone et frais) ({{ $accords->count() }})</h2>
    @forelse ($accords as $item)
        <article class="dossier">
            <p>
                <strong>{{ $item->section->titre() }}</strong> · édition {{ $item->edition }}
                · <x-ui.etat :ton="$item->pastille()">{{ $item->etat(true) }}</x-ui.etat>
            </p>
        </article>
    @empty
        <x-ui.vide>Aucun accord enregistré.</x-ui.vide>
    @endforelse
</x-mise-en-page>
