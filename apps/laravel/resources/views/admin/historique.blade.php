<x-mise-en-page titre="Historique des publications">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a> · <a href="{{ route('admin.rubriques.index') }}">Rubriques</a></p>

    @php
        $optionsStatut = [
            '' => 'Tous les états',
            'a_verifier' => 'À vérifier (diffusées ou en échec)',
            'diffusee' => 'Diffusées, en attente de constat',
            'echec' => 'En échec de constat',
            'constatee' => 'Constatées sur la page publique',
            'envoyee' => 'Envoyées',
            'precision' => 'Précision attendue',
            'acceptee' => 'Acceptées',
            'refusee' => 'Refusées',
            'retiree' => 'Retirées',
        ];
    @endphp

    <form method="get" action="{{ route('admin.historique') }}" aria-label="Filtrer l’historique">
        @if ($siteFiltre)
            <input type="hidden" name="site" value="{{ $siteFiltre->id }}">
            <p class="contexte">Filtré sur : <strong>{{ $siteFiltre->institution->name }} · {{ $siteFiltre->displayName() }}</strong> · <a href="{{ route('admin.historique') }}">Tous les sites</a></p>
        @endif
        <label for="h-circuit">Circuit</label>
        <select id="h-circuit" name="circuit">
            <option value="">Tous</option>
            <option value="rubriques" @selected($filtres['circuit'] === 'rubriques')>Rubriques Ma page</option>
            <option value="formations" @selected($filtres['circuit'] === 'formations')>Formations & groupes</option>
            <option value="horaires" @selected($filtres['circuit'] === 'horaires')>Horaires généraux</option>
            <option value="accords" @selected($filtres['circuit'] === 'accords')>Accords (téléphone / frais)</option>
            <option value="premiere" @selected($filtres['circuit'] === 'premiere')>Première publication</option>
        </select>
        <label for="h-origine">Origine</label>
        <select id="h-origine" name="origine">
            <option value="">Toutes</option>
            <option value="ecole" @selected($filtres['origine'] === 'ecole')>École</option>
            <option value="ntanova" @selected($filtres['origine'] === 'ntanova')>NTanova / Fondateur</option>
        </select>
        <label for="h-statut">État</label>
        <select id="h-statut" name="statut">
            @foreach ($optionsStatut as $cle => $libelle)
                <option value="{{ $cle }}" @selected($filtres['statut'] === $cle)>{{ $libelle }}</option>
            @endforeach
            @if ($filtres['statut'] !== '' && ! array_key_exists($filtres['statut'], $optionsStatut))
                <option value="{{ $filtres['statut'] }}" selected>{{ $filtres['statut'] }}</option>
            @endif
        </select>
        <label for="h-depuis">Depuis</label>
        <input id="h-depuis" type="date" name="depuis" value="{{ $filtres['depuis'] }}">
        <label for="h-jusqua">Jusqu’au</label>
        <input id="h-jusqua" type="date" name="jusqua" value="{{ $filtres['jusqua'] }}">
        <label>
            <input type="checkbox" name="urgent" value="1" @checked($filtres['urgent'])>
            Retraits urgents uniquement
        </label>
        <button type="submit">Filtrer</button>
    </form>

    @if ($filtres['urgent'])
        <p class="alerte" role="status">
            <strong>Filtre actif : retraits urgents uniquement.</strong>
            <a href="{{ route('admin.historique') }}">Afficher tout l’historique</a>
        </p>
    @endif

    <h2>Événements ({{ $entrees->total() }})</h2>
    @forelse ($entrees as $e)
        <article class="dossier">
            <p>
                <strong>{{ $e['circuit'] }}</strong>
                @if ($e['site']) · {{ $e['site']->institution?->name }} ({{ $e['site']->displayName() }})@endif
                · <span class="pastille-etat pastille-attente">{{ $e['statut'] }}</span>
            </p>
            <p>{{ $e['resume'] }}</p>
            <p class="indication">
                Origine : {{ $e['origine'] }} ·
                Auteur : {{ $acteurs->get($e['auteur_id']) ?? 'Inconnu' }}
                @if ($e['decideur_id']) · Décideur : {{ $acteurs->get($e['decideur_id']) ?? 'Inconnu' }}@endif
                · Le {{ $e['date']?->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}
                @if ($e['constate_le']) · Constaté le {{ $e['constate_le']->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}@endif
            </p>
            @if ($e['erreur_constat'])
                <p class="erreur">Dernier échec de constat : {{ $e['erreur_constat'] }}</p>
            @endif
            @if ($e['url_corriger'])
                <p><a href="{{ $e['url_corriger'] }}">Ouvrir pour corriger ou retirer</a></p>
            @endif
            @if (! empty($e['url_constater']))
                <form method="post" action="{{ $e['url_constater'] }}">
                    @csrf
                    <button type="submit" class="action-secondaire">Relancer le constat public</button>
                </form>
            @endif
        </article>
    @empty
        <p>Aucun événement pour ces critères.</p>
    @endforelse

    {{ $entrees->links() }}
</x-mise-en-page>
