@props(['lignes', 'rubrique', 'action', 'champ', 'valeur', 'enseigne' => null, 'urgent' => null])
@use('App\Enums\RubriquePublique')
@use('App\Support\TelephoneCongo')
{{-- Ce que les familles lisent aujourd'hui, et le seul geste pour l'ôter : le même pour un accord donné ici et pour un ancien prix. Sans « action » (un ancien numéro), c'est le retrait urgent, sur « Ma page ». --}}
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
    @if ($action === null)
        @if ($urgent)
            <p>Pour ôter ce numéro, demandez son retrait urgent. Votre page, elle, reste en ligne.</p>
            <p><x-ui.bouton href="{{ $urgent }}" second>Demander son retrait urgent</x-ui.bouton></p>
        @else
            <p>Pour ôter ce numéro, la personne qui tient la page de votre école demande son retrait urgent.</p>
        @endif
    @else
    <form method="post" action="{{ $action }}">
        @csrf
        <input type="hidden" name="{{ $champ }}" value="{{ $valeur }}">
        <x-ui.confirmation name="retrait" value="on">Je retire {{ $ceci }}. Ma page, elle, reste en ligne.</x-ui.confirmation>
        <button class="secondaire">Retirer {{ $ceci }}</button>
    </form>
    @endif
</x-ui.bloc>
