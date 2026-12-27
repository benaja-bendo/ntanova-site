@use('App\Support\Demandes\Place')
@use('App\Models\CampusSectionProposal')
@use('App\Actions\Gouvernance\DesaccordOuvert')
<x-mise-en-page titre="Rubriques des pages (Ma page)" :retour="Place::versATraiter()">
    @php
        $enDesaccord = DesaccordOuvert::parmi($propositions->pluck('campus')->push($traitee?->campus)->filter());
        $etats = ['en_cours' => 'À relire ou à publier', 'ecole' => 'À confirmer par l’école, ou sans réponse', 'refusees' => 'Refusées par l’école',
            'a_verifier' => 'À vérifier', 'tous' => 'À relire, à publier et à vérifier'];
        $filtres = array_filter([$recherche !== '' ? '« '.$recherche.' »' : null, CampusSectionProposal::TOUTES_RUBRIQUES[$rubrique] ?? null,
            $statutFiltre !== 'en_cours' ? $etats[$statutFiltre] : null, $urgentSeulement ? 'Retraits urgents' : null]);
        $suivi = fn (CampusSectionProposal $item): array => ['item' => $item, 'site' => $item->campus, 'desaccord' => in_array($item->campus->institution_id, $enDesaccord, true), 'depuisFile' => true,
            'sansRepresentation' => $representation->estSansRepresentation($item->campus), 'ecoleConfirme' => $representation->ecoleConfirme($item->campus),
            'blocage' => $representation->blocage($item->campus)['motif'] ?? null];
    @endphp
    @if ($traitee)
        <x-ui.demande-traitee :reste="$reste" :site="$traitee->campus">@include('rubriques.suivi', $suivi($traitee) + ['entier' => true])</x-ui.demande-traitee>
    @endif
    <details class="filtres-replies">
        <summary>{{ $filtres ? 'Filtre : '.implode(' · ', $filtres) : 'Filtrer les demandes' }}</summary>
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
                    @foreach ($etats as $cle => $libelle)
                        <option value="{{ $cle }}" @selected($statutFiltre === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <label>
                    <input type="checkbox" name="urgent" value="1" @checked($urgentSeulement ?? false)>
                    Retraits urgents uniquement
                </label>
                <button type="submit">Filtrer</button>
            </form>
        </search>
    </details>
    @if ($filtres && ! $urgentSeulement)<p><a class="lien-compte" href="{{ route('admin.rubriques.index') }}">Enlever les filtres</a></p>@endif

    @if ($urgentSeulement ?? false)
        <x-ui.message role="status">
            <strong>Filtre actif : retraits urgents uniquement.</strong>
            <a href="{{ route('admin.rubriques.index') }}">Afficher toutes les rubriques</a>
        </x-ui.message>
    @endif

    <h2 id="suivante">{{ $traitee ? 'Ensuite : demandes' : 'Demandes' }} à suivre ({{ $propositions->total() }})</h2>
    @forelse ($propositions as $item)
        @include('rubriques.suivi', $suivi($item))
    @empty
        <x-ui.vide>Aucune proposition en cours.</x-ui.vide>
    @endforelse
    {{ $propositions->links() }}

    @if ($sites)
        <h2>Sites actifs · ouvrir « Ma page » (mode préparation / assisté)</h2>
        @forelse ($sites as $site)
            <article class="dossier">
                <h3 class="mt-0">{{ $site->institution->name }} @if ($site->public_number) · nº {{ $site->public_number }} @else · Brouillon @endif</h3>
                @if ($site->label)<p>{{ $site->label }}</p>@endif
                <p>
                    <x-ui.bouton href="{{ route('admin.rubriques.ma-page', $site) }}">Ouvrir Ma page</x-ui.bouton>
                    @if ($site->publication === \App\Enums\Publication::Publiee && $site->public_number)
                        <x-ui.bouton href="{{ route('admin.rubriques.apercu-famille', $site) }}" second>Aperçu famille</x-ui.bouton>
                    @else
                        <x-ui.bouton href="{{ route('admin.catalogue.publier.voir', $site) }}" second>Première publication</x-ui.bouton>
                    @endif
                </p>
            </article>
        @empty
            <x-ui.vide>Aucun site trouvé.</x-ui.vide>
        @endforelse
        {{ $sites->links() }}
    @endif
</x-mise-en-page>
