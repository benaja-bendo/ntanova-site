<x-mise-en-page titre="Formations et groupes de cours">
    <a class="lien-compte" href="{{ route('admin') }}">Administration</a>
    @if ($relecture)
        <details @if ($recherche !== '' || request()->has('ecoles') || $propositions->isEmpty()) open @endif>
            <summary>Aider un établissement à compléter sa page</summary>
            <p>Choisissez le site concerné. Préparez une question précise, puis consignez la réponse reçue avant de proposer une modification.</p>
            @if (auth()->user()->peutEnInterne('publier_sans_compte'))
                <p>L’école n’a pas de compte ? Vous publiez vous-même sa formation, avec sa source.</p>
            @endif
            <p>L’école a un compte ? Vous préparez sa formation, elle la confirme dans son espace.</p>
            <form method="get" action="{{ route('admin.formations.index') }}">
                <label for="recherche">Nom ou numéro de la fiche</label>
                <input type="search" id="recherche" name="recherche" value="{{ $recherche }}" maxlength="100">
                <button>Rechercher</button>
            </form>
            @forelse ($sites as $site)
                <a class="choix" href="{{ route('admin.formations.site',$site) }}">
                    <strong>{{ $site->institution->name }}</strong>
                    <span>@include('formations.lieu')</span>
                </a>
            @empty
                <p>Aucune page publiée et ouverte trouvée.</p>
            @endforelse
            {{ $sites->links() }}
        </details>
    @endif
    <h2>Suivi des propositions</h2>
    @forelse ($propositions as $item)
        @include('formations.suivi', ['site' => $item->campus, 'ecoleConfirme' => $representation->ecoleConfirme($item->campus)])
    @empty
        <p>Aucune proposition en attente.</p>
    @endforelse
    {{ $propositions->links() }}
</x-mise-en-page>
