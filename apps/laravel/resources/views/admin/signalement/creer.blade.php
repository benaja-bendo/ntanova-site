@use('App\Support\Demandes\Place')
@use('App\Actions\Ecoles\LireReleve')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Support\Enseignement')
@php
    $geste = $ecole ? 'ajouter' : 'creer';
    // Après un refus du formulaire, chaque case reste comme la personne l'a laissée.
    $repris = old('geste') === $geste;
    $cochees = fn (string $champ, array $relevees): array => $repris ? (array) old($champ, []) : $relevees;
    $deplie = $repris && array_any(['sigle', 'libelle', 'repere', 'latitude', 'longitude', 'visite', 'cycles', 'equipements'], fn (string $champ): bool => $errors->has($champ));
    $villeProche = $proche && $proche['metres'] <= LireReleve::METRES_VILLE ? $proche['site']->city : null;
@endphp
<p class="indication">{{ $releve ? 'Tout ce que le relais a noté est repris.' : 'Vérifie les renseignements avant d’enregistrer.' }} {{ $ecole ? 'Le lieu est créé en brouillon' : 'L’école est créée en brouillon' }} : rien ne paraît encore.</p>
<form id="fiche" method="post" action="{{ Place::garder(route('admin.signalements.decider', $item)) }}">
    @csrf
    <input type="hidden" name="revision" value="{{ $item->revision }}">
    <input type="hidden" name="geste" value="{{ $geste }}">
    @if ($ecole)
        <input type="hidden" name="ecole" value="{{ $ecole->id }}">
    @else
        <label for="fiche-nom">Nom de l’école</label>
        <input id="fiche-nom" name="nom" maxlength="200" required value="{{ old('nom', $item->school_name) }}">
        <x-erreur champ="nom" viser/>
        <label for="fiche-type">Type</label>
        <select id="fiche-type" name="type">
            @foreach ($item::TYPES as $cle => $libelle)
                <option value="{{ $cle }}" @selected(old('type', $item->kind) === $cle)>{{ $libelle }}</option>
            @endforeach
        </select>
    @endif
    <label for="fiche-ville">Ville ou localité</label>
    @if ($villeProche && ! $item->city)<span class="champ-aide">Proposée d’après l’école connue la plus proche : à vérifier.</span>@endif
    <input id="fiche-ville" name="ville" maxlength="120" required value="{{ old('ville', $item->city ?? $villeProche) }}">
    <x-erreur champ="ville" viser/>
    <label for="fiche-quartier">Arrondissement (facultatif)</label>
    @if ($villeProche && $proche['site']->district)<span class="champ-aide">À {{ LireReleve::distance($proche['metres']) }}, {{ $proche['site']->institution->name }} est à {{ $proche['site']->district }}.</span>@endif
    <input id="fiche-quartier" name="quartier" maxlength="120" value="{{ old('quartier', $item->district) }}">
    <x-erreur champ="quartier" viser/>
    {{-- Déjà rempli : on n'ouvre que pour corriger. Une faute l'ouvre d'elle-même. --}}
    <details class="detail-fiche" @if ($deplie) open @endif>
        <summary>{{ $releve ? 'Corriger le reste du relevé' : 'Nom du lieu et repère' }}</summary>
        @if ($releve)
            <label for="fiche-sigle">Sigle (facultatif)</label>
            @if ($ecole)<span class="champ-aide">Commun à tous les lieux de l’école : un changement sera relu avant de paraître.</span>@endif
            <input id="fiche-sigle" name="sigle" maxlength="24" value="{{ old('sigle', $ecole?->acronym ?? $releve['sigle']) }}">
            <x-erreur champ="sigle" viser/>
        @endif
        <label for="fiche-libelle">Nom de ce lieu (facultatif)</label>
        <span class="champ-aide">Utile si l’école a plusieurs adresses, par exemple « Annexe ».</span>
        <input id="fiche-libelle" name="libelle" maxlength="120" value="{{ old('libelle') }}">
        <x-erreur champ="libelle" viser/>
        <label for="fiche-repere">Repère</label>
        @unless ($releve)<span class="champ-aide">Paraîtra sur la page : aucun nom ni numéro de personne.</span>@endunless
        <input id="fiche-repere" name="repere" maxlength="250" value="{{ old('repere', $releve ? $releve['repere'] : Str::limit(Str::squish($item->evidence['precision'] ?? ''), 250, '')) }}">
        <x-erreur champ="repere" viser/>
        @if ($releve)
            <fieldset class="mt-4">
                <legend>Position</legend>
                <span class="champ-aide">{{ $releve['position'] ? 'Mesurée sur place. Une position modifiée sera notée « prise sur une carte en ligne ».' : 'Non relevée : laisse vide si tu ne la connais pas.' }}</span>
                <label for="fiche-latitude">Latitude</label>
                <input id="fiche-latitude" name="latitude" inputmode="decimal" value="{{ old('latitude', $releve['position']['latitude'] ?? '') }}">
                <x-erreur champ="latitude" viser/>
                <label for="fiche-longitude">Longitude</label>
                <input id="fiche-longitude" name="longitude" inputmode="decimal" value="{{ old('longitude', $releve['position']['longitude'] ?? '') }}">
                <x-erreur champ="longitude" viser/>
            </fieldset>
            <label for="fiche-visite">Date de la visite sur place</label>
            <span class="champ-aide">La page dira « Vue sur place », avec cette date. Sans date, elle dit « sans visite sur place ».</span>
            <input id="fiche-visite" type="date" name="visite" max="{{ ContenuRubrique::jour() }}" value="{{ old('visite', $releve['visite']?->timezone('Africa/Brazzaville')->toDateString()) }}">
            <x-erreur champ="visite" viser/>
            <fieldset class="mt-4">
                <legend>Niveaux</legend>
                <div class="cases-grille">
                    @foreach (Enseignement::CYCLES as $cle => $libelle)
                        <label><input type="checkbox" name="cycles[]" value="{{ $cle }}" @checked(in_array($cle, $cochees('cycles', $releve['niveaux']), true))> {{ $libelle }}</label>
                    @endforeach
                </div>
            </fieldset>
            @if ($releve['equipements'])
                <fieldset class="mt-4">
                    <legend>Équipements vus sur place</legend>
                    <div class="cases-grille">
                        @foreach ($releve['equipements'] as $cle => $etat)
                            <label><input type="checkbox" name="equipements[]" value="{{ $cle }}" @checked(in_array($cle, $cochees('equipements', array_keys($releve['equipements'])), true))> {{ LireReleve::equipement($cle, $etat) }}</label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            @if ($releve['formations'])
                <p class="indication">Les formations vues deviendront une question à poser à l’école, jamais une formation publiée d’office.</p>
            @endif
        @endif
    </details>
    @if ($ecole && $ecole->mandats_globaux + $ecole->promoteurs_globaux > 0)
        <p>{{ $ecole->mandats_globaux }} mandat(s) et {{ $ecole->promoteurs_globaux }} titre(s) de promoteur couvrent toute l’école.</p>
        <label><input type="checkbox" name="portee" value="1" required @checked($repris && old('portee'))> J’ai vérifié que les mandats et titres portant sur toute l’école pourront couvrir ce site.</label>
        <x-erreur champ="portee" viser/>
    @endif
    @if ($proches)
        @include('admin.ecoles-proches', ['depuisReleve' => true])
    @else
        <label><input type="checkbox" name="compare" value="1" required @checked($repris && old('compare'))> J’ai vérifié que {{ $ecole ? 'ce site' : 'cette école' }} n’est pas déjà sur NTanova.</label>
        <x-erreur champ="compare" viser/>
    @endif
    <details class="detail-fiche" @if ($repris && $errors->has('message')) open @endif>
        <summary>Message envoyé {{ $releve ? 'au relais' : 'à la personne' }}</summary>
        <label for="fiche-message">Message envoyé à la personne</label>
        <textarea id="fiche-message" name="message" rows="3" maxlength="500" required>{{ $repris ? old('message') : App\Models\SchoolReport::MESSAGE_CREATION }}</textarea>
        @if ($repris)<x-erreur champ="message" viser/>@endif
    </details>
    @if ($gain)@include('admin.signalement.gain', ['sien' => $repris])@endif
    <button type="submit" @if ($proches) formnovalidate @endif>{{ $proches ? 'Continuer' : ($ecole ? 'Ajouter ce lieu' : 'Créer l’école en brouillon') }}</button>
</form>
