{{-- Sans session ni base : cette page doit tenir quand le reste échoue. --}}
@php
    $code = $exception->getStatusCode();
    [$titre, $explication] = match (true) {
        $code === 403 => ['Accès refusé', 'Votre compte n’a pas accès à cette page.'],
        $code === 404 => ['Page introuvable', 'Cette adresse ne mène à aucune page, ou votre compte ne peut pas l’ouvrir.'],
        $code === 409 => ['La page a changé entre-temps', 'Rien n’a été enregistré. Revenez en arrière, rechargez la page, puis recommencez.'],
        $code === 413 => ['Fichier trop lourd', 'Rien n’a été envoyé. Revenez en arrière, puis choisissez un fichier plus léger.'],
        $code === 419 => ['La page a expiré', 'Rien n’a été envoyé. Revenez en arrière, rechargez la page, puis recommencez.'],
        $code === 429 => ['Trop de demandes', 'Patientez une minute avant de recommencer.'],
        $code >= 500 => ['Un problème est survenu', 'Il vient de notre côté. Réessayez dans un moment.'],
        default => ['Demande impossible', 'Revenez en arrière et vérifiez votre saisie.'],
    };
@endphp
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
                <a class="marque" href="{{ route('accueil') }}">NTanova<span aria-hidden="true">.</span></a>
                <a href="{{ route('mon-compte') }}">Mon compte</a>
            </nav>
        </header>
        <main>
            <h1>{{ $titre }}</h1>
            <p>{{ $explication }}</p>
            <p><a href="{{ route('annuaire') }}/">Voir les écoles</a></p>
        </main>
    </body>
</html>
