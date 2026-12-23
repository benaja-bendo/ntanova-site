@use('App\Models\RelayMission')
<x-mise-en-page titre="Missions des relais">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a> · <a href="{{ route('admin.paie.index') }}">Paie des relais</a></p>

    <h2 id="confier-mission">Confier une mission</h2>
    <p class="indication">Une mission est payée au montant fixé uniquement si elle est validée « Terminée ». « Je n’ai pas pu » ne se paie pas.</p>

    <form method="get" action="{{ route('admin.missions.index') }}#confier-mission" aria-label="Rechercher un site existant pour la mission">
        @if ($statut !== '')<input type="hidden" name="statut" value="{{ $statut }}">@endif
        <label for="m-q-site">Rechercher un site cible (nom, numéro, ville ou quartier — {{ $sites->total() }} site(s) au total)</label>
        <input id="m-q-site" type="search" name="recherche_site" value="{{ $rechercheSite }}" placeholder="Ex. Dolisie, 630001 ou nom d’école">
        <button type="submit" class="secondaire">Filtrer les sites</button>
    </form>

    <form method="post" action="{{ route('admin.missions.confier') }}" aria-labelledby="confier-mission">
        @csrf
        <label for="m-relais">Relais</label>
        <select id="m-relais" name="relay_id" required>
            <option value="">Choisir un relais actif</option>
            @foreach ($relais as $compte)
                <option value="{{ $compte->id }}" @selected(old('relay_id') === $compte->id)>{{ $compte->name }} ({{ $compte->email }})</option>
            @endforeach
        </select>
        <label for="m-site">Site existant (facultatif — page {{ $sites->currentPage() }}/{{ $sites->lastPage() }})</label>
        <select id="m-site" name="campus_id">
            <option value="">Exploration de secteur (sans site précis)</option>
            @if ($siteSelectionne && ! $sites->getCollection()->contains('id', $siteSelectionne->id))
                <option value="{{ $siteSelectionne->id }}" selected>
                    {{ $siteSelectionne->institution->name }} · {{ $siteSelectionne->displayName() }} [{{ $siteSelectionne->publication->libelle() }}] (sélection conservée)
                </option>
            @endif
            @foreach ($sites as $site)
                <option value="{{ $site->id }}" @selected(($siteSelectionne?->id ?? old('campus_id')) === $site->id)>
                    {{ $site->institution->name }} · {{ $site->displayName() }} · {{ $site->city }}@if ($site->public_number) · nº {{ $site->public_number }}@endif · [{{ $site->publication->libelle() }}]
                </option>
            @endforeach
        </select>
        {{ $sites->fragment('confier-mission')->links() }}
        <label for="m-city">Ville</label>
        <input id="m-city" type="text" name="city" value="{{ old('city') }}" required maxlength="120" placeholder="Pointe-Noire">
        <label for="m-sector">Secteur ou quartier (facultatif)</label>
        <input id="m-sector" type="text" name="sector" value="{{ old('sector') }}" maxlength="160">
        <label for="m-title">Objet précis de la mission</label>
        <input id="m-title" type="text" name="title" value="{{ old('title') }}" required maxlength="160">
        <label for="m-instr">Consignes (facultatives)</label>
        <textarea id="m-instr" name="instructions" rows="3" maxlength="600">{{ old('instructions') }}</textarea>
        <label for="m-amount">Montant fixé (FCFA, 0 si bénévole)</label>
        <input id="m-amount" type="text" inputmode="numeric" name="amount_xaf" required value="{{ old('amount_xaf', '500') }}">
        <button type="submit">Confier la mission</button>
    </form>

    <h2>Missions ({{ $missions->total() }})</h2>
    <search>
        <form method="get" action="{{ route('admin.missions.index') }}" aria-label="Filtrer par état">
            <label for="m-filtre">État</label>
            <select id="m-filtre" name="statut">
                <option value="">Tous les états</option>
                @foreach (RelayMission::ETATS as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($statut === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <button type="submit">Filtrer</button>
        </form>
    </search>

    @forelse ($missions as $mission)
        <article class="dossier">
            <p>
                <strong>{{ $mission->title }}</strong>
                · <span class="pastille-etat {{ $mission->status === 'terminee' ? 'pastille-publie' : ($mission->status === 'ouverte' ? 'pastille-attente' : 'pastille-incomplet') }}">{{ RelayMission::ETATS[$mission->status] ?? $mission->status }}</span>
            </p>
            <p class="indication">{{ $mission->relais?->name }} · {{ $mission->city }}@if ($mission->sector) ({{ $mission->sector }})@endif · {{ number_format($mission->amount_xaf, 0, ',', ' ') }} FCFA</p>
            @if ($mission->instructions)<p>{{ $mission->instructions }}</p>@endif
            @if ($mission->close_note)<p><em>Note de clôture :</em> {{ $mission->close_note }}</p>@endif
            @if ($mission->status === 'ouverte')
                <form method="post" action="{{ route('admin.missions.clore', $mission) }}">
                    @csrf
                    <label for="clore-statut-{{ $mission->id }}">Décision</label>
                    <select id="clore-statut-{{ $mission->id }}" name="status" required>
                        <option value="terminee">Terminée (créditer {{ $mission->amount_xaf }} FCFA)</option>
                        <option value="impossible">Je n’ai pas pu (non payée)</option>
                        <option value="annulee">Annulée (non payée)</option>
                    </select>
                    <label for="clore-note-{{ $mission->id }}">Note (facultative)</label>
                    <input id="clore-note-{{ $mission->id }}" type="text" name="note" maxlength="500">
                    <button type="submit">Clôturer</button>
                </form>
            @endif
        </article>
    @empty
        <p>Aucune mission enregistrée.</p>
    @endforelse
    {{ $missions->links() }}
</x-mise-en-page>
