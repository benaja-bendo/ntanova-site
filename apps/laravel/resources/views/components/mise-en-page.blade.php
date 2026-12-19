@props(['titre', 'public' => false])
<!DOCTYPE html>
<html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>{{ $titre }} · NTanova</title>
        @vite('resources/css/app.css')
    </head>
    <body>
        <header class="entete">
            <nav aria-label="Navigation principale">
                <a class="marque" href="{{ url('/') }}">NTanova<span aria-hidden="true">.</span></a>
                @if ($public || ! auth()->check())
                    <a href="{{ route('login') }}">Se connecter</a>
                @elseif (request()->routeIs('mon-compte'))
                    <form method="POST" action="{{ route('logout') }}">@csrf<button class="secondaire mt-0 mr-0">Se déconnecter</button></form>
                @else
                    <a href="{{ route('mon-compte') }}">Mon compte</a>
                @endif
            </nav>
        </header>
        <main>
            <h1>{{ $titre }}</h1>
            @if (session('status') && ! $public)
                <p class="statut" role="status">{{ __(session('status')) }}</p>
            @endif
            @if (!$public && $errors->any())
                <p class="erreur" role="alert">{{ $errors->first() }}</p>
            @endif
            {{ $slot }}
        </main>
    </body>
</html>
