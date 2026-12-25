@props(['lignes', 'rubrique', 'action', 'champ', 'valeur', 'enseigne' => null])
@use('App\Enums\RubriquePublique')
@use('App\Support\TelephoneCongo')
{{-- Ce que les familles lisent aujourd'hui, et le seul geste pour l'ôter : le même pour un accord donné ici et pour un ancien prix. --}}
@php($ceci = $rubrique === RubriquePublique::Telephone ? 'ce numéro' : (count($lignes) > 1 ? 'ces prix' : 'ce prix'))
<x-ui.bloc aria-labelledby="titre-en-ligne">
    <h2 id="titre-en-ligne">Aujourd’hui en ligne</h2>
    @foreach ($lignes as $ligne)
        <p><strong>{{ $rubrique->affichage($ligne) }}</strong></p>
    @endforeach
    {{ $slot }}
    @if ($enseigne !== null)
        <p>{{ TelephoneCongo::memesNumeros($enseigne, $lignes[0])
            ? 'L’enseigne porte aussi ce numéro : il restera sur votre page, avec sa mention « enseigne ». Pour l’ôter partout, demandez son retrait urgent depuis « Ma page ».'
            : 'L’enseigne porte un autre numéro, '.$rubrique->affichage('+'.$enseigne).' : votre page le montrera à la place, avec sa mention « enseigne ».' }}</p>
    @endif
    <form method="post" action="{{ $action }}">
        @csrf
        <input type="hidden" name="{{ $champ }}" value="{{ $valeur }}">
        <x-ui.confirmation name="retrait" value="on">Je retire {{ $ceci }}. Ma page, elle, reste en ligne.</x-ui.confirmation>
        <button class="secondaire">Retirer {{ $ceci }}</button>
    </form>
</x-ui.bloc>
