@use('App\Support\Demandes\Place')
<x-mise-en-page titre="Historique des publications">
    <p><x-ui.vers-a-traiter> · </x-ui.vers-a-traiter><a href="{{ route('admin.rubriques.index') }}">Rubriques</a></p>

    @php
        // Mêmes mots que sur les demandes ; seuls les cas de contrôle de la page n'existent qu'ici.
        $optionsStatut = ['' => 'Tous les états', 'a_verifier' => 'À vérifier (tous les cas)', 'diffusee' => 'À vérifier, contrôle prévu',
            'echec' => 'À vérifier, pas encore visible', 'constatee' => 'En ligne ou retrait vérifié'];
        foreach (['preparee', 'contactee', 'recue', 'envoyee', 'precision', 'acceptee', 'a_confirmer', 'confirmee', 'sans_reponse', 'refusee', 'retiree', 'ancienne_retiree', 'remplacee'] as $etat) {
            $optionsStatut[$etat] = \App\Support\Demandes\MotsDEtat::mot($etat, false);
        }
    @endphp

    <form method="get" action="{{ route('admin.historique') }}" aria-label="Filtrer l’historique">
        @foreach (Place::portee(request())?->valeurs() ?? [] as $nom => $valeur)
            <input type="hidden" name="place[{{ $nom }}]" value="{{ $valeur }}">
        @endforeach
        @if ($siteFiltre)
            <input type="hidden" name="site" value="{{ $siteFiltre->id }}">
            <p class="contexte">Filtré sur : <strong>{{ $siteFiltre->institution->name }} · {{ $siteFiltre->displayName() }}</strong> · <a href="{{ route('admin.historique') }}">Tous les sites</a></p>
        @endif
        <label for="h-circuit">Circuit</label>
        <select id="h-circuit" name="circuit">
            <option value="">Tous</option>
            <option value="rubriques" @selected($filtres['circuit'] === 'rubriques')>Rubriques Ma page</option>
            <option value="formations" @selected($filtres['circuit'] === 'formations')>Formations & groupes</option>
            <option value="horaires" @selected($filtres['circuit'] === 'horaires')>Horaires</option>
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
        <x-ui.message role="status">
            <strong>Filtre actif : retraits urgents uniquement.</strong>
            <a href="{{ route('admin.historique') }}">Afficher tout l’historique</a>
        </x-ui.message>
    @endif

    <h2>Événements ({{ $entrees->total() }})</h2>
    @forelse ($entrees as $e)
        <article class="dossier">
            <p>
                <strong>{{ $e['circuit'] }}</strong>
                @if ($e['site']) · {{ $e['site']->institution?->name }} ({{ $e['site']->displayName() }})@endif
                · <x-ui.etat :ton="$e['pastille']">{{ $e['statut'] }}</x-ui.etat>
            </p>
            <p>{{ $e['resume'] }}</p>
            <p class="indication">
                Origine : {{ $e['origine'] }} ·
                Auteur : {{ $acteurs ? $acteurs->get($e['auteur_id']) ?? 'Inconnu' : ($e['origine'] === 'École' ? 'L’école' : 'NTanova') }}
                @if ($e['decideur_id']) · Décideur : {{ $acteurs ? $acteurs->get($e['decideur_id']) ?? 'Inconnu' : 'NTanova' }}@endif
                · Le {{ $e['date']?->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}
            </p>
            @if ($e['url_corriger'])
                <p><a href="{{ Place::garder($e['url_corriger']) }}">Ouvrir pour corriger ou retirer</a></p>
            @endif
            @if (! empty($e['url_constater']))
                <form method="post" action="{{ $e['url_constater'] }}">
                    @csrf
                    <x-ui.bouton second>Vérifier maintenant</x-ui.bouton>
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucun événement pour ces critères.</x-ui.vide>
    @endforelse

    {{ $entrees->links() }}
</x-mise-en-page>
