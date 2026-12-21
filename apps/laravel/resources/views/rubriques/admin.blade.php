@use('App\Models\CampusSectionProposal')
<x-mise-en-page titre="Rubriques des pages (Ma page)">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a></p>
    <search>
        <form method="get" action="{{ route('admin.rubriques.index') }}" aria-label="Filtrer les propositions">
            <label for="filtre-recherche">Rechercher une école (nom ou numéro)</label>
            <input id="filtre-recherche" type="search" name="recherche" value="{{ $recherche }}">
            <label for="filtre-rubrique">Rubrique</label>
            <select id="filtre-rubrique" name="rubrique">
                <option value="">Toutes les rubriques</option>
                @foreach (CampusSectionProposal::TOUTES_RUBRIQUES as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($rubrique === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <button type="submit">Filtrer</button>
        </form>
    </search>

    <h2>Propositions à suivre (urgences en tête)</h2>
    @forelse ($propositions as $item)
        @include('rubriques.suivi', ['item' => $item, 'site' => $item->campus, 'depuisFile' => true])
    @empty
        <p>Aucune proposition en cours.</p>
    @endforelse
    {{ $propositions->links() }}

    @if ($sites)
        <h2>Sites publiés · ouvrir « Ma page » (mode assisté)</h2>
        @forelse ($sites as $site)
            <article class="dossier">
                <h3 class="mt-0">{{ $site->institution->name }} · nº {{ $site->public_number }}</h3>
                @if ($site->label)<p>{{ $site->label }}</p>@endif
                <p>
                    <a class="action" href="{{ route('admin.rubriques.ma-page', $site) }}">Ouvrir Ma page</a>
                    <a class="action-secondaire" href="{{ route('admin.rubriques.apercu-famille', $site) }}">Aperçu famille</a>
                </p>
            </article>
        @empty
            <p>Aucun site trouvé.</p>
        @endforelse
        {{ $sites->links() }}
    @endif
</x-mise-en-page>
