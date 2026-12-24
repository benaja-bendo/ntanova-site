@use('App\Enums\Publication')
@use('App\Support\Enseignement')
<x-mise-en-page titre="Catalogue des écoles">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a> · <a href="{{ route('admin.signalements.index') }}">File terrain</a> · <a href="{{ route('admin.historique') }}">Historique des décisions</a></p>

    <search>
        <form method="get" action="{{ route('admin.catalogue.index') }}" aria-label="Rechercher dans le catalogue">
            <label for="cat-q">Rechercher (nom, numéro, ville ou quartier, sans sensibilité aux accents)</label>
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
                @if ($site->public_number) · nº {{ $site->public_number }}@else · <em>sans numéro public</em>@endif
                · <span class="pastille-etat {{ $site->publication === Publication::Publiee ? 'pastille-publie' : ($site->publication === Publication::Retiree ? 'pastille-urgent' : 'pastille-incomplet') }}">{{ $site->publication->libelle() }}</span>
            </p>
            <p class="indication">{{ implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood])) ?: 'lieu à préciser' }}</p>
            <p>
                <a href="{{ route('admin.catalogue.site', $site) }}">Dossier complet</a>
                @if ($site->publication === Publication::Publiee && $site->public_number)
                    · <a href="{{ route('admin.rubriques.ma-page', $site) }}">Préparer ou aider sur cette page</a>
                    · <a href="{{ route('admin.formations.site', $site) }}">Formations</a>
                    · <a href="{{ $site->adressePublique() }}/">Page publique</a>
                @elseif ($site->publication === Publication::Brouillon)
                    · <a href="{{ route('admin.rubriques.ma-page', $site) }}">Préparer cette page (brouillon)</a>
                    · <a href="{{ route('admin.formations.site', $site) }}">Formations</a>
                    · <a href="{{ route('admin.catalogue.publier.voir', $site) }}">Préparer la première publication</a>
                @endif
            </p>
        </article>
    @empty
        <p>Aucun site trouvé.</p>
    @endforelse
    {{ $sites->links() }}

    <h2 id="creer-site">Créer un établissement ou ajouter un site (brouillon)</h2>
    <p class="indication">Vérifiez d’abord par la recherche ci-dessus qu’aucune fiche proche n’existe déjà. Pour rattacher à un établissement existant parmi les {{ $etablissements->total() }} établissements, recherchez-le ci-dessous sans troncature.</p>

    <form method="get" action="{{ route('admin.catalogue.index') }}#creer-site" aria-label="Rechercher un établissement existant">
        @if ($recherche !== '')<input type="hidden" name="recherche" value="{{ $recherche }}">@endif
        @if ($statut !== '')<input type="hidden" name="statut" value="{{ $statut }}">@endif
        <label for="cat-q-ecole">Filtrer la liste des établissements existants</label>
        <input id="cat-q-ecole" type="search" name="recherche_ecole" value="{{ $rechercheEcole }}" placeholder="Nom d’établissement (accents tolérés)">
        <button type="submit" class="secondaire">Filtrer les établissements</button>
    </form>

    <form method="post" action="{{ route('admin.catalogue.creer') }}" aria-labelledby="creer-site">
        @csrf
        @if ($message)
            <input type="hidden" name="message" value="{{ $message['reference'] }}">
            <p class="statut">Déjà rempli avec le message <a href="{{ route('admin.messages.detail', $message['reference']) }}">{{ $message['reference'] }}</a> : vérifiez, puis choisissez le statut de l’école.@if ($message['niveaux']) Niveaux annoncés, à confirmer ensuite sur la fiche : {{ $message['niveaux'] }}.@endif</p>
        @endif
        <x-erreur champ="message" viser/>
        <label for="c-ecole">Rattacher à un établissement existant (laisser vide pour créer — page {{ $etablissements->currentPage() }}/{{ $etablissements->lastPage() }}, {{ $etablissements->total() }} au total)</label>
        <select id="c-ecole" name="institution_id">
            <option value="">Nouvel établissement</option>
            @if ($ecoleSelectionnee && ! $etablissements->getCollection()->contains('id', $ecoleSelectionnee->id))
                <option value="{{ $ecoleSelectionnee->id }}" selected>
                    {{ $ecoleSelectionnee->name }} (sélection conservée — {{ $ecoleSelectionnee->mandats_globaux }} mandat(s) global(aux), {{ $ecoleSelectionnee->promoteurs_globaux }} titre(s))
                </option>
            @endif
            @foreach ($etablissements as $ecole)
                <option value="{{ $ecole->id }}" @selected(($ecoleSelectionnee?->id ?? old('institution_id')) === $ecole->id)>
                    {{ $ecole->name }} ({{ $ecole->nb_sites }} site(s)@if ($ecole->mandats_globaux > 0 || $ecole->promoteurs_globaux > 0) · {{ $ecole->mandats_globaux }} mandat(s) global(aux), {{ $ecole->promoteurs_globaux }} titre(s)@endif)
                </option>
            @endforeach
        </select>
        {{ $etablissements->fragment('creer-site')->links() }}
        <x-erreur champ="institution_id" />

        <label><input type="checkbox" name="portee" value="1" @checked(old('portee'))> Si l’établissement choisi possède des mandats ou titres de propriété sur toute l’école, j’ai vérifié qu’ils couvriront ce nouveau site.</label>
        <x-erreur champ="portee" />

        <label for="c-nom">Nom du nouvel établissement</label>
        <input id="c-nom" type="text" name="nom" value="{{ old('nom') }}" maxlength="160">
        <x-erreur champ="nom" viser/>

        <label for="c-type">Statut</label>
        <select id="c-type" name="type">
            <option value="">Choisir</option>
            @foreach (Enseignement::TYPES as $cle => $libelle)
                <option value="{{ $cle }}" @selected(old('type') === $cle)>{{ $libelle }}</option>
            @endforeach
        </select>
        <x-erreur champ="type" viser/>

        <label for="c-libelle">Libellé du site (ex. Campus Centre, facultatif)</label>
        <input id="c-libelle" type="text" name="libelle" value="{{ old('libelle') }}" maxlength="120">
        <label for="c-ville">Ville</label>
        <input id="c-ville" type="text" name="ville" value="{{ old('ville') }}" required maxlength="120">
        <label for="c-quartier">Arrondissement ou quartier (facultatif)</label>
        <input id="c-quartier" type="text" name="quartier" value="{{ old('quartier') }}" maxlength="120">
        <label for="c-repere">Repère (facultatif)</label>
        <span class="champ-aide">Paraîtra sur la page : aucun nom ni numéro de personne.</span>
        <input id="c-repere" type="text" name="repere" value="{{ old('repere') }}" maxlength="250">
        <x-erreur champ="repere" />
        <fieldset>
            <legend>Origine documentée (facultatif, conservé privé)</legend>
            <label for="c-origine">Type d’origine</label>
            <select id="c-origine" name="source_origin">
                <option value="">Non précisé</option>
                @foreach (\App\Models\CampusPublicationProposal::ORIGINES as $cle => $libelle)
                    <option value="{{ $cle }}" @selected(old('source_origin') === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <label for="c-source">Source communicable (ex. répertoire fictif)</label>
            <input id="c-source" type="text" name="source_label" value="{{ old('source_label') }}" maxlength="200">
            <label for="c-ref">Référence privée (ex. code externe ou lien interne)</label>
            <input id="c-ref" type="text" name="source_reference" value="{{ old('source_reference') }}" maxlength="500">
            <label for="c-date">Date de la source (laisser vide si inconnue)</label>
            <input id="c-date" type="date" name="source_date" value="{{ old('source_date') }}" max="{{ now('Africa/Brazzaville')->toDateString() }}">
        </fieldset>
        @if ($proches)
            @include('admin.ecoles-proches', ['ecole' => $ecoleSelectionnee])
            <button type="submit" formnovalidate>Continuer</button>
        @else
            <label><input type="checkbox" name="compare" value="1" required> J’ai vérifié qu’il ne s’agit pas d’un doublon dans le catalogue.</label>
            <x-erreur champ="compare" />
            <button type="submit">Créer le brouillon</button>
        @endif
    </form>
</x-mise-en-page>
