@props(['demande', 'champs' => null])
{{-- Le seul bouton principal d'une demande, avec ce qu'il faut remplir ; sinon, qui doit agir. --}}
@php($geste = $demande->principal)
@if ($geste?->lien)
    @if ($geste->annonce)<p>{{ $geste->annonce }}</p>@endif
    <p data-principal><x-ui.bouton :href="$geste->adresse">{{ $geste->libelle }}</x-ui.bouton></p>
@elseif ($geste)
    {{-- Au téléphone, le bouton qui publie tient au-dessus de la barre : ce qui se lit reste dans la demande. --}}
    @if ($geste->ancre)
        @if ($geste->annonce)<p>{{ $geste->annonce }}</p>@endif
        {{ $champs }}
    @endif
    <form method="post" action="{{ $geste->adresse }}" autocomplete="off" data-principal @if ($geste->ancre) id="{{ $geste->ancre }}" @if ($attente = \App\Http\Middleware\RetourATraiter::attente(request())) data-attente="{{ $attente }}" @endif @endif>
        @csrf
        @foreach ($geste->champs as $nom => $valeur)
            <input type="hidden" name="{{ $nom }}" value="{{ $valeur }}">
        @endforeach
        @unless ($geste->ancre)
            @if ($geste->annonce)<p>{{ $geste->annonce }}</p>@endif
            {{ $champs }}
        @endunless
        <x-ui.bouton :value="$geste->retrait ? 'retirer' : null">{{ $geste->libelle }}</x-ui.bouton>
        @if ($geste->ensuite)<p class="indication">{{ $geste->ensuite }}</p>@endif
    </form>
@elseif ($demande->attend)
    <p data-attend><strong><x-raison :phrase="$demande->attend" :ecole="$demande->ecoleId" :place="$demande->place"/></strong></p>
@endif
