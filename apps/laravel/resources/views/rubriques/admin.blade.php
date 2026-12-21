@use('App\Models\CampusSectionProposal')
<x-mise-en-page titre="Photos, admissions, agréments et actualités">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a></p>
    <form method="get" action="{{ route('admin.rubriques.index') }}">
        <label>Rechercher une école (nom ou numéro)
            <input type="search" name="recherche" value="{{ $recherche }}">
        </label>
        <label>Rubrique
            <select name="rubrique">
                <option value="">Toutes les rubriques</option>
                @foreach (CampusSectionProposal::RUBRIQUES as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($rubrique === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit">Filtrer</button>
    </form>

    <h2>Propositions à suivre</h2>
    @forelse ($propositions as $item)
        @include('rubriques.suivi', ['item' => $item, 'site' => $item->campus])
    @empty
        <p>Aucune proposition en cours.</p>
    @endforelse
    {{ $propositions->links() }}

    @if ($sites)
        <h2>Sites publiés</h2>
        @forelse ($sites as $site)
            <article class="dossier">
                <h3 class="mt-0">{{ $site->institution->name }} · nº {{ $site->public_number }}</h3>
                @if ($site->label)<p>{{ $site->label }}</p>@endif
                <p>
                    @foreach (CampusSectionProposal::RUBRIQUES as $cle => $libelle)
                        <a href="{{ route('admin.rubriques.site', [$site, $cle]) }}">{{ $libelle }}</a>@unless($loop->last) · @endunless
                    @endforeach
                </p>
            </article>
        @empty
            <p>Aucun site trouvé.</p>
        @endforelse
        {{ $sites->links() }}
    @endif
</x-mise-en-page>
