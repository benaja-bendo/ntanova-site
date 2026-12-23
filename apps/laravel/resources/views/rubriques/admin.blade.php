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
            <label for="filtre-statut">État</label>
            <select id="filtre-statut" name="statut">
                <option value="en_cours" @selected(($statutFiltre ?? 'en_cours') === 'en_cours')>En cours (à relire ou diffuser)</option>
                <option value="ecole" @selected(($statutFiltre ?? 'en_cours') === 'ecole')>Envoyées à l’école : à confirmer, refusées, sans réponse</option>
                <option value="a_verifier" @selected(($statutFiltre ?? 'en_cours') === 'a_verifier')>Publiées, à vérifier sur la page</option>
                <option value="tous" @selected(($statutFiltre ?? 'en_cours') === 'tous')>En cours et à vérifier sur la page</option>
            </select>
            <label>
                <input type="checkbox" name="urgent" value="1" @checked($urgentSeulement ?? false)>
                Retraits urgents uniquement
            </label>
            <button type="submit">Filtrer</button>
        </form>
    </search>

    @if ($urgentSeulement ?? false)
        <p class="alerte" role="status">
            <strong>Filtre actif : retraits urgents uniquement.</strong>
            <a href="{{ route('admin.rubriques.index') }}">Afficher toutes les rubriques</a>
        </p>
    @endif

    <h2>Propositions à suivre ({{ $propositions->total() }} · urgences en tête)</h2>
    @forelse ($propositions as $item)
        @include('rubriques.suivi', [
            'item' => $item,
            'site' => $item->campus,
            'depuisFile' => true,
            'sansRepresentation' => $representation->estSansRepresentation($item->campus),
            'ecoleConfirme' => $representation->ecoleConfirme($item->campus),
        ])
    @empty
        <p>Aucune proposition en cours.</p>
    @endforelse
    {{ $propositions->links() }}

    @if ($sites)
        <h2>Sites actifs · ouvrir « Ma page » (mode préparation / assisté)</h2>
        @forelse ($sites as $site)
            <article class="dossier">
                <h3 class="mt-0">{{ $site->institution->name }} @if ($site->public_number) · nº {{ $site->public_number }} @else · Brouillon @endif</h3>
                @if ($site->label)<p>{{ $site->label }}</p>@endif
                <p>
                    <a class="action" href="{{ route('admin.rubriques.ma-page', $site) }}">Ouvrir Ma page</a>
                    @if ($site->publication === \App\Enums\Publication::Publiee && $site->public_number)
                        <a class="action-secondaire" href="{{ route('admin.rubriques.apercu-famille', $site) }}">Aperçu famille</a>
                    @else
                        <a class="action-secondaire" href="{{ route('admin.catalogue.publier.voir', $site) }}">Première publication</a>
                    @endif
                </p>
            </article>
        @empty
            <p>Aucun site trouvé.</p>
        @endforelse
        {{ $sites->links() }}
    @endif
</x-mise-en-page>
