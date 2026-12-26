@use('App\Actions\Pages\FraisPublics')
@use('App\Actions\Relais\GainDuReleve')
{{-- Ce qui sera compté au relais, et pourquoi. « $sien » : le formulaire qui revient est celui-ci. --}}
@php
    $sien = $sien && ! $errors->has('crediter_relais');
    $cible = $gain['nom'] === null ? 'au relais' : 'à '.$gain['nom'];
    $compte = $sien ? (bool) old('crediter_relais') : $gain['propose'];
    $montant = $sien && old('montant_relais') !== null ? old('montant_relais') : GainDuReleve::MONTANT;
@endphp
<fieldset class="gain-releve" id="gain" @if (! $gain['refus']) data-gain="{{ $cible }}" @endif>
    <legend>Ce que gagne {{ $gain['nom'] ?? 'le relais' }}</legend>
    <x-erreur champ="crediter_relais"/>
    @if ($gain['refus'])
        <p>{{ $gain['refus'] }}</p>
    @else
        <input type="hidden" name="gain_lu" value="{{ $gain['lu'] }}">
        <p role="status" data-gain-dit><strong>{{ $compte ? (is_numeric($montant) ? FraisPublics::argent($montant) : 'Un gain').' seront comptés '.$cible.'.' : 'Rien ne sera compté.' }}</strong></p>
        @if ($gain['manque'])
            <p>Hors de ta règle :</p>
            <ul>@foreach ($gain['manque'] as $manque)<li>{{ $manque }}</li>@endforeach</ul>
        @else
            <p class="indication">{{ Str::ucfirst(implode(', ', $gain['tient'])) }}.</p>
        @endif
        <label><input type="checkbox" name="crediter_relais" value="1" @checked($compte)> <span>Compter ce relevé</span></label>
        <div class="gain-montant">
            <x-ui.champ nom="montant_relais" libelle="Montant en FCFA" inputmode="numeric" maxlength="9" autocomplete="off" :value="$montant" :fautif="$sien"/>
        </div>
    @endif
</fieldset>
