{{--
    Le gabarit des pages avec session (connexion, compte, espaces privés) : jamais indexées, jamais mises en cache
    (routes/web.php), sans script. Les jetons de la session restent sur le serveur : rien ici ne les affiche.
--}}
@props(['titre'])
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ $titre }} · NTanova</title>
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" href="/icone.svg" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/css/pages/espace.css'])
</head>
<body class="espace">
    <header class="espace-entete">
        <a class="espace-marque" href="{{ route('accueil') }}">NTanova</a>
        {{ $entete ?? '' }}
    </header>
    <main class="espace-contenu" id="contenu">
        @if (session('statut'))
            <p class="espace-statut" role="status">{{ session('statut') }}</p>
        @endif
        {{ $slot }}
    </main>
</body>
</html>
