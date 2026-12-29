@use('App\Enums\NiveauPage')
@use('App\Support\Enseignement')
<section class="panneau source" id="source">
    <h2>Source de la fiche</h2>
    @if($site->registry_source === 'meppsa' && $niveau->niveau === NiveauPage::Ajoutee)
        <p>Établissement référencé depuis l’annuaire général (enseignement général). La position exacte, le statut et les séries restent à confirmer sur place ou avec la direction.</p>
    @else
        <p>{{ $niveau->niveau->explication() }}</p>
    @endif
    <p class="note">Page nº {{ $numero }}@if($site->updated_at) · Mise à jour le {{ Enseignement::date($site->updated_at) }}@endif</p>
    <a class="lien-icone" href="{{ $racine }}{{ route('methode', absolute: false) }}/">Comment NTanova vérifie</a>
</section>
