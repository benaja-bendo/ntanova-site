@props(['ancienne', 'site', 'mandat'])
@use('App\Enums\RubriquePublique')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
{{-- Les prix repris de l'ancien site, dans l'espace de l'école : elle les retire comme un accord donné ici. --}}
@php($ceci = count($ancienne['lignes']) > 1 ? 'ces prix' : 'ce prix')
<x-ui.bloc aria-labelledby="titre-ancien-prix">
    <h2 id="titre-ancien-prix">Aujourd’hui en ligne</h2>
    @foreach ($ancienne['lignes'] as $ligne)
        <p><strong>{{ RubriquePublique::Frais->affichage($ligne) }}</strong></p>
    @endforeach
    <p>Repris de l’ancien site NTanova · Publication autorisée le {{ collect($ancienne['dates'])->map(fn (string $jour): string => Enseignement::date($jour))->join(', ', ' et le ') }}.</p>
    <form method="post" action="{{ AdressesEcole::retirerAncienPrix($site, $mandat) }}">
        @csrf
        <input type="hidden" name="ancienne" value="{{ $ancienne['preuve'] }}">
        <x-ui.confirmation name="retrait" value="on">Je retire {{ $ceci }}. Ma page, elle, reste en ligne.</x-ui.confirmation>
        <button class="secondaire">Retirer {{ $ceci }}</button>
    </form>
</x-ui.bloc>
