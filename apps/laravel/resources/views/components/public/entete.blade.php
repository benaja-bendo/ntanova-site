@props(['rubrique' => null, 'racine' => '', 'vitrine' => false, 'compte' => null])
{{-- Le même en-tête sur le site, à l’entrée du compte et dans « Mon compte ». « racine » : l’adresse du site, depuis un autre espace. --}}
@php
    // Une page publique ne sait pas qui la lit : un cookie de visite ne prouve rien. Le libellé reste donc le même pour tous.
    $compte ??= [route('mon-compte'), 'Mon compte', false];
    $navigation = [
        'ecoles' => [$racine.'/ecoles/', 'Écoles et formations'],
        'orienter' => [$racine.'/orienter/', 'S’orienter'],
        'directions' => [$racine.'/pour-les-ecoles/', 'Pour les écoles'],
    ];
@endphp
<header class="bandeau">
    <nav class="cadre" aria-label="Navigation principale">
        <a class="marque" href="{{ route('accueil') }}" aria-label="NTanova, accueil"><x-public.marque/>NTanova</a>
        <div class="portails">
            @foreach($navigation as $cle => [$url, $libelle])
                <a href="{{ $url }}" @if($rubrique === $cle) aria-current="true" @endif>{{ $libelle }}</a>
            @endforeach
        </div>
        {{-- Le site public ne démarre pas de session. Seul Mon compte vérifie les accès. --}}
        @unless($vitrine)<span class="pays">Congo-Brazzaville</span>@endunless
        @if($compte)
            <a class="compte" href="{{ $compte[0] }}" @if($compte[2]) aria-current="page" @endif><x-public.icone nom="compte"/>{{ $compte[1] }}</a>
        @endif
        <details class="menu">
            {{-- Le cadre refait montre une croix quand le menu est ouvert. --}}
            <summary><x-public.icone nom="menu"/>@if($vitrine)<x-public.icone nom="fermer"/>@endif<span>Menu</span></summary>
            <div>
                @foreach($navigation as $cle => [$url, $libelle])
                    <a href="{{ $url }}" @if($rubrique === $cle) aria-current="true" @endif>{{ $libelle }}</a>
                @endforeach
                <a href="{{ $racine }}/villes/">Villes et quartiers</a>
                <a href="{{ Illuminate\Support\Facades\Route::has('ecole.entree') ? route('ecole.entree') : route('mon-compte') }}">Espace écoles</a>
                <a href="{{ $racine }}/contact/">Contacter NTanova</a>
            </div>
        </details>
    </nav>
</header>
