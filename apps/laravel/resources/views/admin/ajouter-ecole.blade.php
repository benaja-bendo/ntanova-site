@use('App\Models\CampusPublicationProposal')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
{{-- Quatre champs pour ajouter une école. Les écoles qui ressemblent se comparent avant toute création. --}}
@php
    $retour = match (true) {
        Place::portee(request()) !== null => null,
        $message !== null => ['adresse' => route('admin.messages.detail', $message['reference']), 'libelle' => 'Message'],
        default => ['adresse' => route('admin.catalogue.index', $venue[Place::ECOLES] ?? []), 'libelle' => 'Écoles'],
    };
    $partout = $ecole ? $ecole->acces_partout + $ecole->titres_partout : 0;
    $rares = ['libelle', 'repere', 'source_origin', 'source_label', 'source_reference', 'source_date'];
    $precise = array_filter($rares, fn (string $champ): bool => filled(old($champ)) || $errors->has($champ)) !== [];
@endphp
<x-mise-en-page :titre="$ecole ? 'Ajouter un lieu' : 'Ajouter une école'" :retour="$retour">
    @if ($ecole)
        <x-ui.bloc>
            <p><strong>{{ $ecole->name }}</strong></p>
            <p>{{ $ecole->campuses->isEmpty() ? 'Aucun lieu enregistré pour l’instant.' : 'Déjà enregistré : '.$ecole->campuses->map(fn ($lieu) => $lieu->nomEtVille($ecole->campuses))->implode(' ; ').'.' }}</p>
        </x-ui.bloc>
    @endif
    <form id="ajouter" method="post" action="{{ Place::garder(route('admin.catalogue.creer', $venue)) }}">
        @csrf
        <input type="hidden" name="envoi" value="{{ Str::uuid7() }}">
        @if ($message)
            <input type="hidden" name="message" value="{{ $message['reference'] }}">
            <x-ui.message ton="succes">Déjà rempli avec le message <a href="{{ route('admin.messages.detail', $message['reference']) }}">{{ $message['reference'] }}</a> : vérifie, puis choisis le type d’école.@if ($message['niveaux']) Niveaux annoncés, à confirmer ensuite sur la fiche : {{ $message['niveaux'] }}.@endif</x-ui.message>
        @endif
        <x-erreur champ="message" viser/>
        @if ($ecole)
            <input type="hidden" name="institution_id" value="{{ $ecole->id }}">
            <x-erreur champ="nom" viser/>
        @else
            <x-ui.champ nom="nom" libelle="Nom de l’école" :value="old('nom', $nom)" maxlength="160" required/>
            <label for="type">Type d’école</label>
            <select id="type" name="type" required>
                <option value="">Choisir</option>
                @foreach (Enseignement::TYPES as $cle => $libelle)
                    <option value="{{ $cle }}" @selected(old('type') === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="type" viser/>
        @endif
        <x-ui.champ nom="ville" libelle="Ville" :value="old('ville')" maxlength="120" required/>
        <x-ui.champ nom="quartier" libelle="Quartier ou arrondissement (facultatif)" :value="old('quartier')" maxlength="120"/>

        <details @if ($precise) open @endif>
            <summary>Repère, source (facultatif)</summary>
            <x-ui.champ nom="repere" libelle="Repère pour trouver l’école" aide="Paraîtra sur la page : aucun nom ni numéro de personne." :value="old('repere')" maxlength="250"/>
            <x-ui.champ nom="libelle" libelle="Nom de ce lieu" aide="Seulement si l’école a plusieurs adresses. Par exemple : Annexe Nord." :value="old('libelle')" maxlength="120"/>
            <fieldset>
                <legend>D’où vient l’information ? Gardé en privé</legend>
                <label for="source_origin">Origine</label>
                <select id="source_origin" name="source_origin">
                    <option value="">Non précisée</option>
                    @foreach (CampusPublicationProposal::ORIGINES as $cle => $libelle)
                        <option value="{{ $cle }}" @selected(old('source_origin') === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <x-ui.champ nom="source_label" libelle="Source" aide="Par exemple : un répertoire, une page internet, un appel." :value="old('source_label')" maxlength="200"/>
                <x-ui.champ nom="source_reference" libelle="Référence" aide="Un code ou un lien, pour la retrouver." :value="old('source_reference')" maxlength="500"/>
                <x-ui.champ nom="source_date" libelle="Date de la source" type="date" :value="old('source_date')" max="{{ now('Africa/Brazzaville')->toDateString() }}"/>
            </fieldset>
        </details>

        @if ($partout)
            <x-ui.confirmation name="portee">{{ Enseignement::nombre($partout, 'personne a déjà accès', 'personnes ont déjà accès') }} à toute l’école. J’ai vérifié qu’elle{{ $partout > 1 ? 's peuvent' : ' peut' }} aussi gérer ce lieu.</x-ui.confirmation>
            <x-erreur champ="portee" viser/>
        @endif
        @if ($proches)
            @include('admin.ecoles-proches', ['ecole' => $ecole])
            <x-ui.bouton formnovalidate>Continuer</x-ui.bouton>
        @else
            <x-ui.bouton>{{ $ecole ? 'Ajouter ce lieu' : 'Ajouter l’école' }}</x-ui.bouton>
            <p class="indication">Si une école enregistrée lui ressemble, tu compares avant que rien ne soit créé. Les familles ne voient rien pour l’instant.</p>
        @endif
    </form>

    @if ($etablissements)
        <details id="autre-lieu" @if ($rechercheEcole !== '' || $etablissements->currentPage() > 1) open @endif>
            <summary>Ajouter un lieu à une école déjà enregistrée</summary>
            <form method="get" action="{{ route('admin.catalogue.ajouter') }}#autre-lieu">
                @foreach ($venue[Place::ECOLES] ?? [] as $cle => $valeur)<input type="hidden" name="ecoles[{{ $cle }}]" value="{{ $valeur }}">@endforeach
                <x-ui.champ nom="recherche_ecole" libelle="Son nom, tel qu’il est enregistré" type="search" :value="$rechercheEcole" maxlength="120"/>
                <x-ui.bouton second>Chercher</x-ui.bouton>
            </form>
            @if ($rechercheEcole === '' && $etablissements->isNotEmpty())<h2>Enregistrées sans aucun lieu</h2>@endif
            @if ($rechercheEcole !== '' && $etablissements->isEmpty())<x-ui.vide>Aucune école enregistrée ne porte ce nom.</x-ui.vide>@endif
            <div class="lignes-ecoles">
                @foreach ($etablissements as $connue)
                    <x-ui.ligne :href="route('admin.catalogue.ajouter', ['ecole' => $connue->id] + $venue)"><strong>{{ $connue->name }}</strong><span>{{ $connue->lieux ? Enseignement::nombre($connue->lieux, 'lieu', 'lieux') : 'Aucun lieu' }}</span></x-ui.ligne>
                @endforeach
            </div>
            {{ $etablissements->links('admin.pages') }}
        </details>
    @endif
</x-mise-en-page>
