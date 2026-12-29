@use('App\Support\Enseignement')
<section class="panneau source" id="source">
    <h2>Source de la fiche</h2>
    @if($issueAnnuaire)
        <p>Établissement référencé depuis l’annuaire général du ministère (<a href="https://annuaire.meppsa.cg/" rel="noreferrer">e-MEPPSA</a>). NTanova n’a pas encore vérifié cette fiche sur place.</p>
        <p>Avant de vous déplacer, confirmez l’adresse et les classes ouvertes auprès de l’établissement. <a href="{{ $racine }}{{ route('methode', absolute: false) }}/#m-corriger">Faire corriger la fiche</a></p>
    @else
        <p>{{ $niveau->niveau->explication() }}</p>
        @if($site->registry_source === 'meppsa')
            <p>Source initiale de la fiche · <a href="https://annuaire.meppsa.cg/" rel="noreferrer">Annuaire e-MEPPSA</a></p>
        @endif
    @endif
    <p class="note">Page nº {{ $numero }}@if($site->updated_at) · Mise à jour le {{ Enseignement::date($site->updated_at) }}@endif</p>
    <a class="lien-icone" href="{{ $racine }}{{ route('methode', absolute: false) }}/">Comment NTanova vérifie</a>
</section>
