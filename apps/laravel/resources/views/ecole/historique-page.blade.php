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
                · <span class="pastille-etat {{ $item->pastille() }}">{{ $item->etat(true) }}</span>
            </p>
            <p class="indication">
                Mis à jour le {{ $item->updated_at?->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}
            </p>
        </article>
    @empty
        <p>Aucune demande de rubrique enregistrée.</p>
    @endforelse

    <h2>Formations et groupes ({{ $formations->count() }})</h2>
    @forelse ($formations as $item)
        <article class="dossier">
            <p>
                <strong>{{ ElementFormation::resume($item) }}</strong>
                · <span class="pastille-etat {{ $item->pastille() }}">{{ $item->etat(true) }}</span>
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
                · <span class="pastille-etat {{ $item->pastille() }}">{{ $item->etat(true) }}</span>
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
                · <span class="pastille-etat {{ $item->pastille() }}">{{ $item->etat(true) }}</span>
            </p>
        </article>
    @empty
        <p>Aucun accord enregistré.</p>
    @endforelse
</x-mise-en-page>
