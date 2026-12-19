@props(['mandat','nom'=>true])
<p class="contexte">@if($nom){{ $mandat->institution->name }} · @endif<strong>{{ $mandat->libelle() }}</strong> · {{ $mandat->campus?->displayName() ?? 'Tout l’établissement' }}</p>
<x-changer-ecole :ecole="$mandat->institution"/>
