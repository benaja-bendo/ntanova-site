@use('App\Support\IdentiteEcole')
{{-- La façade de l'école : son nom, son lieu, sa photo publique, et la page que voient les familles. --}}
@php
    $nom = $mandat->institution->name;
    $seul = $plusieurs ? null : $sites->first();
    $public = $seul && $enLigne->contains($seul->id);
    $lieu = $seul ? $seul->nomEtVille().($seul->public_number ? " · nº\u{A0}".$seul->public_number : '')
        : ($plusieurs ? $sites->count().' lieux : '.$sites->map->displayName($sites)->implode(', ') : ($mandat->campus?->nomEtVille() ?? 'Tout l’établissement'));
    $identite = new IdentiteEcole($mandat->institution);
@endphp
<header class="tete-ecole">
    @if ($public && $seul->vignette)
        <img src="{{ route('annuaire.media', [$seul->public_number, $seul->vignette, 'apercu']) }}" alt="" width="192" height="128">
    @else
        <span class="tete-photo" aria-hidden="true" style="background-color:{{ $identite->couleur }};color:{{ $identite->encre }}">{{ $identite->initiales }}</span>
    @endif
    <div>
        <p class="tete-bonjour">Bonjour {{ auth()->user()->name }}</p>
        <h1 @class(['nom-long' => mb_strlen($nom) > 45])>{{ $nom }}</h1>
        <p>{{ $lieu }}</p>
        <p class="tete-fonction"><strong>{{ $mandat->libelle() }}</strong>@if ($plusieurs) · {{ $mandat->campus?->displayName() ?? 'Tout l’établissement' }}@endif</p>
    </div>
    <div class="tete-liens">
        @if ($public)<a href="{{ $seul->adressePublique() }}/"><x-public.icone nom="oeil"/>Voir la page en ligne</a>@endif
        <x-changer-ecole :ecole="$mandat->institution"/>
    </div>
</header>
