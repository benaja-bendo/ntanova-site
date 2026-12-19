@props(['index'])
@php($prefixe='tarifs['.$index.']')
@php($chemin='tarifs.'.$index.'.')
<fieldset class="dossier">
    <legend>Tarif {{ $index + 1 }}</legend>
    <label>Année scolaire
        <input name="{{ $prefixe }}[annee]" maxlength="30" value="{{ old($chemin.'annee') }}" required>
    </label>
    <label>Cycle
        <select name="{{ $prefixe }}[cycle]" required>
            <option value="">Choisir</option>
            @foreach (\App\Actions\Pages\FraisPublics::CYCLES as $cle=>$titre)
                <option value="{{ $cle }}" @selected(old($chemin.'cycle') === $cle)>{{ $titre }}</option>
            @endforeach
        </select>
    </label>
    <label>Classe ou formation, si nécessaire
        <input name="{{ $prefixe }}[classe]" maxlength="40" value="{{ old($chemin.'classe') }}">
    </label>
    <label>Présentation
        <select name="{{ $prefixe }}[mode]" required>
            @foreach (\App\Actions\Pages\FraisPublics::MODES as $cle=>$titre)
                <option value="{{ $cle }}" @selected(old($chemin.'mode') === $cle)>{{ $titre }}</option>
            @endforeach
        </select>
    </label>
    <label>Montant ou minimum
        <input name="{{ $prefixe }}[montant]" type="number" inputmode="numeric" min="0" max="50000000" value="{{ old($chemin.'montant') }}" required>
    </label>
    <label>Maximum pour une fourchette
        <input name="{{ $prefixe }}[maximum]" type="number" inputmode="numeric" min="0" max="50000000" value="{{ old($chemin.'maximum') }}">
    </label>
    <label>Période
        <select name="{{ $prefixe }}[periode]" required>
            <option value="">Choisir</option>
            @foreach (\App\Actions\Pages\FraisPublics::PERIODES as $cle=>$titre)
                <option value="{{ $cle }}" @selected(old($chemin.'periode') === $cle)>{{ ucfirst($titre) }}</option>
            @endforeach
        </select>
    </label>
    <label>Autre période, à préciser
        <input name="{{ $prefixe }}[detail]" maxlength="80" value="{{ old($chemin.'detail') }}">
    </label>
    <label>Nombre de mois facturés pour un tarif mensuel
        <input name="{{ $prefixe }}[mois]" type="number" inputmode="numeric" min="1" max="12" value="{{ old($chemin.'mois') }}">
    </label>
    <details @if(old($chemin.'inscription')!==null || old($chemin.'reinscription')!==null || old($chemin.'cantine')!==null) open @endif>
        <summary>Inscription, réinscription ou cantine</summary>
        @foreach (['inscription'=>'Inscription','reinscription'=>'Réinscription','cantine'=>'Cantine'] as $cle=>$titre)
            <label>{{ $titre }}
                <input name="{{ $prefixe }}[{{ $cle }}]" type="number" inputmode="numeric" min="0" max="50000000" value="{{ old($chemin.$cle) }}">
            </label>
        @endforeach
        <label>Période de la cantine
            <select name="{{ $prefixe }}[periode_cantine]">
                <option value="">Choisir, si applicable</option>
                @foreach (\App\Actions\Pages\FraisPublics::CANTINE as $cle=>$titre)
                    <option value="{{ $cle }}" @selected(old($chemin.'periode_cantine') === $cle)>{{ ucfirst($titre) }}</option>
                @endforeach
            </select>
        </label>
    </details>
    <label>Conditions visibles par les familles
        <textarea name="{{ $prefixe }}[conditions]" maxlength="300">{{ old($chemin.'conditions') }}</textarea>
    </label>
</fieldset>
