@props(['titre', 'intro' => null, 'saisie' => true])
{{-- Entrer, créer un compte, retrouver son accès : le cadre du site autour d’un seul formulaire. « saisie » : la page demande des informations. --}}
<x-public.page vitrine class="acces" :titre="$titre" description="Votre compte personnel NTanova." :indexable="false" :canonique="false"
    :compte="match (true) { auth()->check() => null, request()->routeIs('two-factor.login') => false, default => [route('login'), 'Se connecter', request()->routeIs('login')] }"
    :assets="['resources/css/acces.css', 'resources/js/acces.js', ...($errors->any() ? ['resources/js/erreur-visible.js'] : [])]">
    <div @class(['acces-page', 'acces-entree' => request()->routeIs('login')])>
        <header class="acces-tete">
            <h1>{{ $titre }}</h1>
            <img src="/build/assets/livre-transparent-480.webp" width="480" height="432" alt="" fetchpriority="low">
        </header>
        @if($intro)<p class="acces-intro">{{ $intro }}</p>@endif
        @if($saisie && App\Support\Demonstration::active())
            <p class="acces-note"><strong>Démonstration</strong> · Utilisez uniquement des informations fictives.</p>
        @endif
        @if(session('status'))<x-ui.message ton="succes" role="status">{{ __(session('status')) }}</x-ui.message>@endif
        {{ $slot }}
    </div>
</x-public.page>
