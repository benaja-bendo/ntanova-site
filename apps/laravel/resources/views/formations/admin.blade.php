@use('App\Support\Demandes\Place')
@use('App\Actions\Gouvernance\DesaccordOuvert')
@php($enDesaccord = DesaccordOuvert::parmi($propositions->pluck('campus')->push($traitee?->campus)->filter()))
<x-mise-en-page titre="Formations et groupes de cours" :retour="Place::versATraiter()">
    @php($suivi = fn ($item): array => ['item' => $item, 'site' => $item->campus, 'desaccord' => in_array($item->campus->institution_id, $enDesaccord, true), 'ecoleConfirme' => $representation->ecoleConfirme($item->campus), 'blocage' => $representation->blocage($item->campus)['motif'] ?? null])
    @if ($traitee)
        <x-ui.demande-traitee :reste="$reste">@include('formations.suivi', $suivi($traitee))</x-ui.demande-traitee>
    @endif
    @if ($relecture)
        <details @if ($recherche !== '' || request()->has('ecoles') || ($propositions->isEmpty() && ! $traitee)) open @endif>
            <summary>Aider un établissement à compléter sa page</summary>
            <p>Choisis le site concerné. Prépare une question précise, puis consigne la réponse reçue avant de proposer une modification.</p>
            @if (auth()->user()->peutEnInterne('publier_sans_compte'))
                <p>L’école n’a pas de compte ? Tu publies toi-même sa formation, avec sa source.</p>
            @endif
            <p>L’école a un compte ? Tu prépares sa formation, elle la confirme dans son espace.</p>
            <form method="get" action="{{ route('admin.formations.index') }}">
                <label for="recherche">Nom ou numéro de la fiche</label>
                <input type="search" id="recherche" name="recherche" value="{{ $recherche }}" maxlength="100">
                <button>Rechercher</button>
            </form>
            @forelse ($sites as $site)
                <x-ui.ligne href="{{ route('admin.formations.site',$site) }}">
                    <strong>{{ $site->institution->name }}</strong>
                    <span>@include('formations.lieu')</span>
                </x-ui.ligne>
            @empty
                <x-ui.vide>Aucune page publiée et ouverte trouvée.</x-ui.vide>
            @endforelse
            {{ $sites->links() }}
        </details>
    @endif
    <h2 id="suivante">{{ $traitee ? 'Ensuite : demandes' : 'Demandes' }} à suivre ({{ $propositions->total() }})</h2>
    @forelse ($propositions as $item)
        @include('formations.suivi', $suivi($item))
    @empty
        <x-ui.vide>Aucune proposition en attente.</x-ui.vide>
    @endforelse
    {{ $propositions->links() }}
</x-mise-en-page>
