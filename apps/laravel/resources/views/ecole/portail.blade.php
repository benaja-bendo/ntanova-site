@php
    $siteRacine = rtrim(route('accueil'), '/');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Espace écoles · NTanova</title>
    <meta name="description" content="Outil professionnel pour gérer la page publique, les échanges familles et l’équipe de votre établissement sur NTanova.">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/favicon-48.png" sizes="48x48">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    @vite(['resources/css/public.css', 'resources/css/vitrine.css', 'resources/css/acces.css'])
</head>
<body class="vitrine acces acces-pro">
    <a href="#contenu" class="evitement">Aller au contenu</a>
    <header class="pro-entete">
        <div class="pro-entete-inner">
            <a class="pro-marque" href="{{ route('ecole.bienvenue') }}">
                <x-public.marque/>
                <span>NTanova</span>
                <span class="pro-badge">Espace écoles</span>
            </a>
            <a class="pro-retour-site" href="{{ $siteRacine }}/">Annuaire public <span aria-hidden="true">→</span></a>
        </div>
    </header>

    <main id="contenu" tabindex="-1" class="pro-main">
        <div class="pro-grille">
            <section class="pro-panneau" aria-labelledby="pro-titre">
                <p class="pro-eyebrow">Outil professionnel pour les établissements</p>
                <h1 id="pro-titre">Pilotez la présence de votre établissement sur NTanova.</h1>
                <p class="pro-lead">Un seul espace pour tenir votre page publique à jour, répondre aux familles et organiser votre équipe au Congo-Brazzaville.</p>
                <ul class="pro-points">
                    <li>
                        <span class="pro-point-icone"><x-public.icone nom="ecole"/></span>
                        <div>
                            <strong>Page publique en temps réel</strong>
                            <span>Photos, cycles, horaires, formations, frais et coordonnées publiés instantanément.</span>
                        </div>
                    </li>
                    <li>
                        <span class="pro-point-icone"><x-public.icone nom="message"/></span>
                        <div>
                            <strong>Questions des familles centralisées</strong>
                            <span>Répondez directement aux parents avec des réponses prêtes tirées de votre page.</span>
                        </div>
                    </li>
                    <li>
                        <span class="pro-point-icone"><x-public.icone nom="equipe"/></span>
                        <div>
                            <strong>Équipe et droits maîtrisés</strong>
                            <span>Invitez vos collaborateurs et définissez précisément qui peut publier ou répondre.</span>
                        </div>
                    </li>
                </ul>
                <p class="pro-pied-panneau">Compte unique NTanova · Connexion sécurisée</p>
            </section>

            <section class="pro-carte-col" aria-labelledby="pro-action-titre">
                <div class="pro-carte">
                    @if(App\Support\Demonstration::active())
                        <p class="acces-note pro-note-demo"><strong>Démonstration</strong> · Environnement d’essai sur données fictives.</p>
                    @endif
                    <h2 id="pro-action-titre">Accéder à votre espace</h2>
                    <p class="pro-carte-intro">Connectez-vous avec votre compte NTanova pour ouvrir le tableau de bord de votre établissement.</p>

                    <a class="bouton pro-cta" href="{{ route('ecole.connexion') }}">Se connecter à mon établissement</a>

                    <p class="acces-ou"><span>Première visite ?</span></p>

                    <a class="pro-action-secondaire" href="{{ route('representation.index') }}">
                        <strong>Revendiquer mon établissement</strong>
                        <span>Vous dirigez une école au Congo-Brazzaville ? Demandez votre accès officiel.</span>
                    </a>

                    <p class="pro-aide-invitation">
                        Vous avez reçu une invitation par e-mail ? Cliquez sur <strong>Se connecter</strong> avec cette adresse.
                    </p>
                </div>
            </section>
        </div>
    </main>

    <footer class="pro-pied">
        <div class="pro-pied-inner">
            <span>NTanova · Espace écoles</span>
            <nav aria-label="Liens utiles">
                <a href="{{ $siteRacine }}/pour-les-ecoles/">Découvrir l’espace écoles</a>
                <a href="{{ $siteRacine }}/confidentialite/">Confidentialité</a>
                <a href="{{ $siteRacine }}/contact/">Contacter NTanova</a>
            </nav>
        </div>
    </footer>
</body>
</html>
