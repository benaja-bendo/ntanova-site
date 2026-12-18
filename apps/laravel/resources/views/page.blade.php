<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>@yield('titre') · NTanova</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/jetons.css">
    <link rel="stylesheet" href="/annuaire.css">
</head>
<body>
    <header>
        <div class="cadre">
            <a href="/ecoles/"><img src="/favicon.svg" width="38" height="30" alt=""> NTanova</a>
            <span>Essai local</span>
        </div>
    </header>
    <main class="cadre">
        @yield('contenu')
    </main>
</body>
</html>
