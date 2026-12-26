@use('App\Actions\Pages\ChangerPublication')
@use('App\Http\Middleware\RetourATraiter')
{{-- Retirer la page de cette école, ou la reprendre : la suite se dit avant, le motif reste écrit si le geste est refusé. --}}
@php
    $retirer = $mode === 'retirer';
    $repris = old('geste_page') === $mode;
@endphp
<form method="post" action="{{ route('admin.publication.'.$mode, $site).RetourATraiter::suffixe(['dossier' => $site->id, 'venue' => $ici->venue]) }}" data-geste-page="{{ $mode }}">
    @csrf
    <input type="hidden" name="version" value="{{ $site->page_version }}">
    <input type="hidden" name="geste_page" value="{{ $mode }}">
    @if ($retirer)
        <p>Les familles ne la verront plus. Les photos, les prix, le numéro et les horaires en seront enlevés : pour la remettre en ligne, il faudra la compléter de nouveau.</p>
        @if ($fermees)<p data-fermees="{{ $fermees['nombre'] }}"><strong>{{ ChangerPublication::annonce($fermees) }}</strong></p>@endif
        @if ($aUnCompte)<p>L’école garde son compte. Pour remettre sa page en ligne, elle devra la confirmer.</p>@endif
    @else
        <p>Rien ne paraîtra tout de suite. Les prix, le numéro et les photos retirés ne reviennent pas seuls.</p>
    @endif
    <x-ui.champ nom="motif" :id="'motif-'.$mode" :libelle="$retirer ? 'Pourquoi retirer cette page (obligatoire, gardé en privé)' : 'Pourquoi la reprendre (obligatoire, gardé en privé)'" lignes="2" maxlength="500" required :fautif="$repris" :autofocus="$repris && $errors->has('motif')">{{ $repris ? old('motif') : '' }}</x-ui.champ>
    <x-ui.bouton :second="$second" :value="$retirer ? 'retirer' : null">{{ $retirer ? 'Retirer la page' : 'Reprendre en brouillon' }}</x-ui.bouton>
</form>
