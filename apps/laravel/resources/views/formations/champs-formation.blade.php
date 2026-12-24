@use('App\Support\Enseignement')
@php
    $valeur = fn ($champ,$existant) => $initial ? $existant : ($saisie[$champ] ?? '');
    $rythmes = $initial ? ($formation?->schedules ?? []) : $saisie['rythmes'];
@endphp
<label for="titre">Nom de la formation (obligatoire)</label>
<input id="titre" name="titre" required maxlength="160" value="{{ $valeur('titre',$formation?->title) }}">
<x-erreur champ="titre" viser/>
<div class="champs-paires">
    <div>
        <label for="cycle">Niveau proposé sur ce site (obligatoire)</label>
        <select id="cycle" name="cycle" required>
            <option value="">Choisir un niveau</option>
            @foreach (array_intersect_key(Enseignement::CYCLES,array_flip($cycles)) as $cle=>$libelle)
                <option value="{{ $cle }}" @selected($valeur('cycle',$formation?->cycle) === $cle)>{{ $libelle }}</option>
            @endforeach
        </select>
        <x-erreur champ="cycle" viser/>
    </div>
    <div>
        <label for="diplome">Diplôme</label>
        <select id="diplome" name="diplome">
            <option value="">Non précisé</option>
            @foreach (Enseignement::DIPLOMES as $cle=>$libelle)
                <option value="{{ $cle }}" @selected($valeur('diplome',$formation?->diploma) === $cle)>{{ $libelle }}</option>
            @endforeach
        </select>
        <x-erreur champ="diplome" viser/>
    </div>
</div>
<p class="indication">Les informations à confirmer restent vides. Les tarifs demandent un accord séparé.</p>
@if ($domaines)
    <label for="domaine">Domaine</label>
    <select name="domaine" id="domaine">
        <option value="">À préciser</option>
        @foreach ($domaines as $cle=>$libelle)
            <option value="{{ $cle }}" @selected($valeur('domaine',$formation?->domain) === $cle)>{{ $libelle }}</option>
        @endforeach
    </select>
    <x-erreur champ="domaine" viser/>
@endif
<div class="grid grid-cols-2 gap-3">
    <label>Durée<input name="duree" type="number" step="0.01" min="0.01" max="9999.99" value="{{ $valeur('duree',$formation?->duration) }}"></label>
    <label>Unité
        <select name="unite">
            <option value="">Choisir</option>
            <option value="mois" @selected($valeur('unite',$formation?->duration_unit) === 'mois')>Mois</option>
            <option value="annee" @selected($valeur('unite',$formation?->duration_unit) === 'annee')>Années</option>
        </select>
    </label>
</div>
<x-erreur champ="duree" viser/>
<x-erreur champ="unite" viser/>
<fieldset>
    <legend>Quand ont lieu les cours ?</legend>
    <div class="cases-grille">
        @foreach (Enseignement::RYTHMES as $cle=>$libelle)
            <label><input type="checkbox" name="rythmes[]" value="{{ $cle }}" @checked(in_array($cle,$rythmes,true))> {{ $libelle }}</label>
        @endforeach
    </div>
    <x-erreur champ="rythmes" viser/>
    <p class="indication">Les jours et heures exacts se renseignent ensuite pour chaque groupe.</p>
</fieldset>
<details @if ($errors->hasAny(['serie', 'admission', 'selection', 'emetteur'])) open @endif>
    <summary>Série, admission et diplôme</summary>
    @foreach (['serie', 'admission', 'selection', 'emetteur'] as $champ)
        <x-erreur :champ="$champ" viser/>
    @endforeach
    <label>Série<input name="serie" maxlength="20" value="{{ $valeur('serie',$formation?->track) }}"></label>
    <label>Niveau d’admission<input name="admission" maxlength="80" value="{{ $valeur('admission',$formation?->admission_level) }}"></label>
    <label>Mode de sélection
        <select name="selection">
            <option value="">Non précisé</option>
            @foreach (Enseignement::SELECTION as $cle=>$libelle)
                <option value="{{ $cle }}" @selected($valeur('selection',$formation?->selection) === $cle)>{{ $libelle }}</option>
            @endforeach
        </select>
    </label>
    <label>Organisme qui délivre le diplôme<input name="emetteur" maxlength="120" value="{{ $valeur('emetteur',$formation?->diploma_issuer) }}"></label>
</details>
