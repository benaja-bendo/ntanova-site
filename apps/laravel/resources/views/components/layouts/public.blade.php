{{-- Gabarit des pages publiques (PagePublique.astro). Liens internes relatifs : route(nom, paramètres, false). --}}
@props(['titre'])
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @unless (config('ntanova.indexable'))
        <meta name="robots" content="noindex,nofollow">
    @endunless
    <title>{{ $titre }} · NTanova</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @vite('resources/css/app.css')
</head>
<body>
    <header>
        <div class="cadre">
            <a href="{{ route('ecoles.index', absolute: false) }}">
                <img src="{{ asset('favicon.svg') }}" width="38" height="30" alt=""> NTanova
            </a>
            <span>Essai local</span>
        </div>
    </header>
    <main class="cadre">
        {{ $slot }}
    </main>
</body>
</html>
