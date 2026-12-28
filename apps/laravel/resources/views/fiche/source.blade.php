@use('App\Support\Enseignement')
<section class="panneau source">
    <h2>Source de la fiche</h2>
    <p>{{ $niveau->niveau->libelle() }} · {{ $niveau->precision() }}</p>
    <p class="note">Page nº {{ $numero }}@if($site->updated_at) · Mise à jour le {{ Enseignement::date($site->updated_at) }}@endif</p>
    <a class="lien-icone" href="{{ $racine }}{{ route('methode', absolute: false) }}/">Comment NTanova vérifie</a>
</section>
