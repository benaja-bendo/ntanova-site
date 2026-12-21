@use('App\Enums\Publication')
@use('App\Support\Enseignement')
<x-mise-en-page titre="Catalogue des écoles">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a> · <a href="{{ route('admin.signalements.index') }}">File terrain</a></p>

    <search>
        <form method="get" action="{{ route('admin.catalogue.index') }}" aria-label="Rechercher dans le catalogue">
            <label for="cat-q">Rechercher (nom, numéro, ville ou quartier)</label>
            <input id="cat-q" type="search" name="recherche" value="{{ $recherche }}">
            <label for="cat-statut">Publication</label>
            <select id="cat-statut" name="statut">
                <option value="">Tous les statuts</option>
                @foreach (Publication::cases() as $etat)
                    <option value="{{ $etat->value }}" @selected($statut === $etat->value)>{{ $etat->value }}</option>
                @endforeach
            </select>
            <button type="submit">Chercher</button>
        </form>
    </search>

    <h2>Sites du catalogue ({{ $sites->total() }})</h2>
    @forelse ($sites as $site)
        <article class="dossier">
            <p>
                <strong>{{ $site->institution->name }}</strong>
                @if ($site->label) · {{ $site->label }}@endif
                @if ($site->public_number) · nº {{ $site->public_number }}@endif
                · <span class="pastille-etat {{ $site->publication === Publication::Publiee ? 'pastille-publie' : ($site->publication === Publication::Retiree ? 'pastille-urgent' : 'pastille-incomplet') }}">{{ $site->publication->value }}</span>
            </p>
            <p class="indication">{{ implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood])) }}</p>
            @if ($site->publication === Publication::Publiee && $site->public_number)
                <p>
                    <a href="{{ route('admin.rubriques.ma-page', $site) }}">Ouvrir Ma page (mode assisté)</a> ·
                    <a href="{{ route('admin.formations.site', $site) }}">Formations</a> ·
                    <a href="{{ $site->adressePublique() }}/">Page publique</a>
                </p>
            @endif
        </article>
    @empty
        <p>Aucun site trouvé.</p>
    @endforelse
    {{ $sites->links() }}

    <h2 id="creer-site">Créer un établissement ou ajouter un site (brouillon)</h2>
    <p class="indication">Vérifiez d’abord par la recherche ci-dessus qu’aucune fiche proche n’existe déjà.</p>
    <form method="post" action="{{ route('admin.catalogue.creer') }}" aria-labelledby="creer-site">
        @csrf
        <label for="c-ecole">Rattacher à un établissement existant (laisser vide pour créer)</label>
        <select id="c-ecole" name="institution_id">
            <option value="">Nouvel établissement</option>
            @foreach ($etablissements as $ecole)
                <option value="{{ $ecole->id }}">{{ $ecole->name }}</option>
            @endforeach
        </select>
        <label for="c-nom">Nom du nouvel établissement</label>
        <input id="c-nom" type="text" name="nom" maxlength="160">
        <label for="c-type">Statut</label>
        <select id="c-type" name="type">
            <option value="">Choisir</option>
            @foreach (Enseignement::TYPES as $cle => $libelle)
                <option value="{{ $cle }}">{{ $libelle }}</option>
            @endforeach
        </select>
        <label for="c-libelle">Libellé du site (ex. Campus Centre, facultatif)</label>
        <input id="c-libelle" type="text" name="libelle" maxlength="120">
        <label for="c-ville">Ville</label>
        <input id="c-ville" type="text" name="ville" required maxlength="120">
        <label for="c-quartier">Arrondissement ou quartier (facultatif)</label>
        <input id="c-quartier" type="text" name="quartier" maxlength="120">
        <label><input type="checkbox" name="compare" value="1" required> J’ai vérifié qu’il ne s’agit pas d’un doublon dans le catalogue.</label>
        <button type="submit">Créer le brouillon</button>
    </form>
</x-mise-en-page>
