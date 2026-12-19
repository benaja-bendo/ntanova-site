@props(['mandat'])
<p class="contexte"><strong>{{ $mandat->libelle() }}</strong> · {{ $mandat->campus?->displayName() ?? 'Tout l’établissement' }}</p>
<nav aria-label="Changer d’espace">
    <a href="{{ route('ecole.choisir', $mandat->institution_id) }}">Changer de fonction</a>
</nav>
