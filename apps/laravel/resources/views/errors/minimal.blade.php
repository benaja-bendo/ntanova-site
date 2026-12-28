@use('App\Http\Middleware\ExigerAdministration')
{{-- Sans session ni base : cette page doit tenir quand le reste échoue. Elle ne lit que l'adresse demandée. --}}
@php
    $code = $exception->getStatusCode();
    $racine = rtrim(route('accueil'), '/');
    $hotes = config('espaces.hotes') ?: [];

    // L'espace où la personne se trouvait. Après un refus, seulement s'il s'ouvre pour elle : l'espace relais refuse d'un bloc,
    // l'administration l'a noté en passant, et l'entrée des écoles accueille tout compte.
    $refus = $code === 403;
    $espace = match (true) {
        request()->getHost() === ($hotes['ecole'] ?? null) => [route('ecole.entree'), 'Retour à mes écoles'],
        request()->getHost() === ($hotes['relais'] ?? null), request()->is('relais', 'relais/*') => $refus ? null : [route('relais'), 'Retour à l’espace relais'],
        request()->is('admin', 'admin/*') => $refus && ! request()->attributes->get(ExigerAdministration::PEUT_ENTRER) ? null : [route('admin'), 'Retour à l’administration'],
        request()->is('mon-ecole/*', 'mon-compte', 'mon-compte/*')
            || request()->routeIs('ecole.*', 'equipe.*', 'fonctions.*', 'accords.*', 'horaires.*', 'promoteur.*') => [route('mon-compte'), 'Retour à mon compte'],
        default => null,
    };
    // Après un envoi, l'écran d'où il est parti, rouvert à neuf. Une adresse d'ailleurs ne sert jamais.
    $origine = request()->headers->get('referer');
    $origine = ! request()->isMethodSafe() && is_string($origine) && str_starts_with($origine, request()->getSchemeAndHttpHost().'/') ? $origine : null;
    $recommencer = $origine ? 'Rouvrez la page, puis recommencez.' : 'Revenez en arrière, rechargez la page, puis recommencez.';
    // Contact et Contribuer gardent le texte dans l'onglet.
    $texteGarde = $origine && request()->routeIs('contact.envoyer', 'contribuer.envoyer');
    $preparation = $code === 409 && request()->routeIs('admin.catalogue.publier.decider');

    [$titre, $explication, $bouton] = match (true) {
        $preparation => ['Cette préparation ne vaut plus', 'Rien n’a été publié : l’école a changé depuis cette préparation. Relisez-la, puis préparez une nouvelle publication.',
            [route('admin.catalogue.publier.voir', request()->route('site')), 'Préparer une nouvelle publication']],
        $code === 401 => ['Connexion fermée', 'Rien n’a été enregistré. Connectez-vous de nouveau, puis recommencez.', [$origine ?? route('login'), 'Se connecter']],
        // Un lien reçu par courriel dont la signature a expiré : le compte n’est pas en cause.
        $exception instanceof \Illuminate\Routing\Exceptions\InvalidSignatureException => ['Ce lien ne vaut plus', 'Il a expiré ou il est incomplet. Rien n’a changé : demandez un nouveau lien, puis ouvrez le dernier message reçu.',
            [route('verification.notice'), 'Demander un nouveau lien']],
        $code === 403 => ['Accès refusé', 'Votre compte n’a pas accès à cette page. « Mon compte » montre vos espaces, et son menu permet de se déconnecter.', [route('mon-compte'), 'Ouvrir Mon compte']],
        $code === 404 => ['Page introuvable', $espace ? 'Cette adresse ne mène à aucune page, ou votre compte ne peut pas l’ouvrir.'
            : 'Cette adresse ne mène à aucune page. Cherchez l’école par son nom, sa ville ou son quartier.', null],
        $code === 409 => ['La page a changé entre-temps', 'Rien n’a été enregistré. '.($origine ? 'Reprenez depuis l’écran de départ : il montre ce qui a changé.' : $recommencer),
            [$origine, 'Revenir à l’écran de départ']],
        $code === 413 => ['Fichier trop lourd', 'Rien n’a été envoyé. '.($origine ? 'Revenez au formulaire' : 'Revenez en arrière').', puis choisissez un fichier plus léger.', [$origine, 'Revenir au formulaire']],
        $code === 419 => ['La page a expiré', 'Rien n’a été envoyé. '.($texteGarde ? 'Rouvrez la page, puis touchez « Reprendre mon texte ».' : $recommencer), [$origine, 'Rouvrir la page']],
        $code === 429 => ['Trop de demandes', 'Patientez une minute avant de recommencer.', [$origine, 'Revenir au formulaire']],
        $code >= 500 => ['Un problème est survenu', 'Il vient de notre côté. Réessayez dans un moment.', [request()->isMethodSafe() ? request()->fullUrl() : $origine, 'Réessayer']],
        default => ['Demande impossible', 'Revenez en arrière et vérifiez votre saisie.', [$origine, 'Revenir au formulaire']],
    };
    // L'accueil d'un espace ne renvoie pas vers lui-même, et aucun bouton ne se répète.
    $liens = array_values(array_filter([$bouton, $espace], fn (?array $lien): bool => filled($lien[0] ?? null)));
    if ($espace && (rtrim($espace[0], '/') === request()->url() || $bouton && $bouton[0] === $espace[0])) {
        $liens = array_slice($liens, 0, -1);
    }
    $chercher = $code === 404 && ! $espace;
@endphp
<x-public.page vitrine :titre="$titre" :description="$explication" :indexable="false" :canonique="false" :racine="$racine"
    :assets="['resources/css/recherche.css','resources/css/editorial.css']">
    <div class="cadre ed-page">
        <header class="ed-entree">
            <div>
                <p class="ed-kicker">Erreur {{ $code }}</p>
                <h1>{{ $titre }}</h1>
                <p>{{ $explication }}</p>
                @unless($chercher)
                    <div class="actions">
                        @foreach($liens as [$adresse, $libelle])
                            <a @class(['bouton', 'secondaire' => ! $loop->first]) href="{{ $adresse }}">{{ $libelle }}</a>
                        @endforeach
                        <a @class(['lien-icone' => $liens, 'bouton' => ! $liens]) href="{{ route('annuaire') }}/">Voir les écoles</a>
                    </div>
                @endunless
            </div>
            <img width="270" height="180" alt="" src="/dessins/repere-fiche.svg">
        </header>
        @if($chercher)
            <form role="search" method="get" action="{{ route('annuaire') }}/">
                <x-public.champs/>
            </form>
            <p><a class="lien-icone" href="{{ route('annuaire') }}/">Voir les écoles</a></p>
        @endif
    </div>
</x-public.page>
