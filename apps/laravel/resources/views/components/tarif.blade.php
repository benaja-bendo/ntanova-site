@props(['index', 'valeurs' => null])
@php
    $prefixe = 'tarifs['.$index.']';
    $chemin = 'tarifs.'.$index.'.';
    $ligne = $valeurs ?? old('tarifs.'.$index);
    $lire = fn (string $champ) => is_array($ligne) && is_scalar($ligne[$champ] ?? null) ? (string) $ligne[$champ] : null;
@endphp
<fieldset class="dossier" id="tarif-{{ $index + 1 }}">
    <legend>Tarif {{ $index + 1 }}</legend>
    <x-erreur :champ="'tarifs.'.$index" viser/>
    <label>Année scolaire (obligatoire)
        <input name="{{ $prefixe }}[annee]" maxlength="30" value="{{ $lire('annee') }}" placeholder="2026-2027" required>
    </label>
    <x-erreur :champ="$chemin.'annee'" viser/>
    <label>Cycle (obligatoire)
        <select name="{{ $prefixe }}[cycle]" required>
            <option value="">Choisir</option>
            @foreach (\App\Actions\Pages\FraisPublics::CYCLES as $cle=>$titre)
                <option value="{{ $cle }}" @selected($lire('cycle') === $cle)>{{ $titre }}</option>
            @endforeach
        </select>
    </label>
    <x-erreur :champ="$chemin.'cycle'" viser/>
    <label>Classe ou formation (facultatif)
        <input name="{{ $prefixe }}[classe]" maxlength="40" value="{{ $lire('classe') }}">
    </label>
    <x-erreur :champ="$chemin.'classe'" viser/>
    <label>Présentation (obligatoire)
        <select name="{{ $prefixe }}[mode]" required>
            @foreach (\App\Actions\Pages\FraisPublics::MODES as $cle=>$titre)
                <option value="{{ $cle }}" @selected($lire('mode') === $cle)>{{ $titre }}</option>
            @endforeach
        </select>
    </label>
    <x-erreur :champ="$chemin.'mode'" viser/>
    <label>Montant ou minimum, en FCFA (obligatoire)
        <input name="{{ $prefixe }}[montant]" type="number" inputmode="numeric" min="0" max="50000000" value="{{ $lire('montant') }}" required>
    </label>
    <x-erreur :champ="$chemin.'montant'" viser/>
    <label>Maximum, seulement pour une fourchette
        <input name="{{ $prefixe }}[maximum]" type="number" inputmode="numeric" min="0" max="50000000" value="{{ $lire('maximum') }}">
    </label>
    <x-erreur :champ="$chemin.'maximum'" viser/>
    <label>Période (obligatoire)
        <select name="{{ $prefixe }}[periode]" required>
            <option value="">Choisir</option>
            @foreach (\App\Actions\Pages\FraisPublics::PERIODES as $cle=>$titre)
                <option value="{{ $cle }}" @selected($lire('periode') === $cle)>{{ ucfirst($titre) }}</option>
            @endforeach
        </select>
    </label>
    <x-erreur :champ="$chemin.'periode'" viser/>
    <label>Quelle période, seulement pour une autre période
        <input name="{{ $prefixe }}[detail]" maxlength="80" value="{{ $lire('detail') }}">
    </label>
    <x-erreur :champ="$chemin.'detail'" viser/>
    <label>Nombre de mois facturés, seulement pour un tarif mensuel (facultatif)
        <input name="{{ $prefixe }}[mois]" type="number" inputmode="numeric" min="1" max="12" value="{{ $lire('mois') }}">
    </label>
    <x-erreur :champ="$chemin.'mois'" viser/>
    <details @if (collect(['inscription', 'reinscription', 'cantine', 'periode_cantine'])->contains(fn ($champ) => $lire($champ) !== null || $errors->has($chemin.$champ))) open @endif>
        <summary>Inscription, réinscription ou cantine (facultatif)</summary>
        @foreach (['inscription'=>'Inscription','reinscription'=>'Réinscription','cantine'=>'Cantine'] as $cle=>$titre)
            <label>{{ $titre }}, en FCFA
                <input name="{{ $prefixe }}[{{ $cle }}]" type="number" inputmode="numeric" min="0" max="50000000" value="{{ $lire($cle) }}">
            </label>
            <x-erreur :champ="$chemin.$cle" viser/>
        @endforeach
        <label>Période de la cantine
            <select name="{{ $prefixe }}[periode_cantine]">
                <option value="">Choisir, si applicable</option>
                @foreach (\App\Actions\Pages\FraisPublics::CANTINE as $cle=>$titre)
                    <option value="{{ $cle }}" @selected($lire('periode_cantine') === $cle)>{{ ucfirst($titre) }}</option>
                @endforeach
            </select>
        </label>
        <x-erreur :champ="$chemin.'periode_cantine'" viser/>
    </details>
    <label>Conditions visibles par les familles (facultatif)
        <textarea name="{{ $prefixe }}[conditions]" maxlength="300">{{ $lire('conditions') }}</textarea>
    </label>
    <x-erreur :champ="$chemin.'conditions'" viser/>
</fieldset>
