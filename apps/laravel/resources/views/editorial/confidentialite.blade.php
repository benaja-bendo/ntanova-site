<x-public.page titre="Confidentialité et données personnelles"
    description="Découvrez ce que NTanova publie, qui reçoit vos messages et comment faire corriger ou retirer une photo, un numéro ou une fiche."
    vitrine :assets="['resources/css/editorial.css']">
    <article class="ed-page cadre ed-article">
        <header class="ed-entree">
            <div>
                <p class="ed-kicker">Confidentialité</p>
                <h1>Vos données personnelles</h1>
                <p>Un numéro visible sur une enseigne peut aussi être le vôtre. Vous pouvez nous demander de l’enlever, comme toute information qui vous concerne.</p>
                <div class="actions">
                    <a class="bouton" href="{{ route('contribuer') }}/?type=retrait&amp;depuis=confidentialite">Demander un retrait</a>
                    <a class="lien-icone" href="#droits">Voir les étapes et délais</a>
                </div>
            </div>
        </header>

        <section class="ed-section" id="ce-que-nous-gardons">
            <h2>Ce que nous publions et ce que nous gardons</h2>
            <p>Une fiche décrit une école ou un centre. L’établissement peut être connu par ce qu’on voit de la rue. Les autres renseignements demandent une vérification adaptée à leur origine.</p>
            <dl class="ed-regles">
                <dt>Fiche publique et photos</dt>
                <dd>Chacun peut voir le nom, les niveaux, le repère, la position, les photos retenues et les dates disponibles. À défaut de contact autorisé, le numéro visible sur l’enseigne peut apparaître. Après retrait, la fiche et ses photos sont conservées douze mois, moins si vous demandez leur effacement. NTanova garde les photos écartées pour vérification pendant douze mois après leur envoi.</dd>
                <dt>Informations données avec l’accord de la direction</dt>
                <dd>Les frais, le contact autorisé et le mot de la direction sont publics tant que l’accord daté vaut. Les contacts privés de vérification restent accessibles à NTanova pendant la vie de la fiche. Leur effacement peut être demandé.</dd>
                <dt>Messages envoyés à NTanova</dt>
                <dd>Le texte, les coordonnées choisies et le suivi de la demande sont réservés à l’administration de NTanova pour examiner le message et répondre si vous le souhaitez. Les formulaires du site conservent le contenu chiffré pendant douze mois après clôture, ou trente jours après classement comme indésirable. Les sauvegardes peuvent en garder une copie jusqu’à trente jours de plus.</dd>
                <dt>Échanges directs par WhatsApp ou e-mail</dt>
                <dd>NTanova efface sa copie douze mois après le dernier échange. La suppression d’un message du formulaire ne supprime pas les échanges dans les services de messagerie.</dd>
            </dl>
            <p>L’effacement des formulaires est programmé chaque jour. Les autres opérations manuelles de conservation sont revues deux fois par an. Des éléments peuvent rester jusqu’au passage suivant.</p>
        </section>

        <section class="ed-section" id="ou-sont-les-donnees">
            <h2>Où sont les données&nbsp;?</h2>
            @if(config('contributions.stockage'))
                <p>{{ config('contributions.stockage') }}</p>
            @elseif(app()->isLocal() || config('espaces.simulation'))
                <p>Cette démonstration utilise des données fictives conservées localement. N’y envoyez aucune information réelle.</p>
            @else
                <p><a href="{{ route('contact') }}/?sujet=donnees&amp;depuis=confidentialite">Demandez à NTanova</a> où sont conservées vos informations avant de les transmettre.</p>
            @endif
            <p>La connexion avec Google, si vous la choisissez, fait intervenir Google. Une conversation sur WhatsApp passe par Meta. Le courrier électronique de NTanova passe par Infomaniak en Suisse. <a href="{{ route('mentions-legales') }}/#hebergement">Consulter les mentions sur l’hébergement</a>.</p>
            <p>Certains services sont situés hors du Congo-Brazzaville. Lors de la précédente revue du 25 novembre 2026, NTanova n’avait pas encore accompli la démarche d’information de la CNPD pour les transferts à l’étranger.</p>
        </section>

        <section class="ed-section" id="visiteurs">
            <h2>Quand vous consultez l’annuaire</h2>
            <p>Vous pouvez lire les fiches et les pages d’orientation sans compte. Votre navigateur transmet au serveur votre adresse IP, les pages demandées et les recherches que vous lancez. Ne saisissez aucune information privée dans la recherche.</p>
            <p>Pour mesurer l’utilité de l’annuaire sans suivi individuel, NTanova tient uniquement des compteurs quotidiens agrégés côté serveur (visites de pages, recherches, partages, clics sur le menu des rubriques et sur les moyens de contact ou l’itinéraire), sans cookie, sans adresse IP enregistrée et sans conserver le texte des recherches. D’une recherche, il compte seulement les mots que l’annuaire connaît déjà, comme une ville, un niveau ou une matière.</p>
            <p>La direction d’une école peut consulter les totaux de sa page sur les trente derniers jours complets. Ces chiffres ne permettent pas de suivre le parcours d’une personne.</p>
            <p>Si vous choisissez « Aider NTanova à améliorer la navigation » en bas de l’annuaire, nous comptons aussi les passages entre deux étapes. L’onglet retient la dernière étape pendant 30 minutes sans activité. NTanova reçoit uniquement deux catégories, sans identifiant ni école. Vous pouvez arrêter cette mesure au même endroit. Les totaux déjà comptés restent dans les statistiques.</p>
            <p>Vos réponses aux six activités d’orientation restent dans la page. Si vous ouvrez une liste proposée, le serveur reçoit le filtre choisi comme pour toute autre recherche.</p>
            <p>La recherche autour de votre position nécessite votre autorisation. Les demandes de fond de carte correspondent à la zone consultée. Le lien d’une fiche indique le site de l’école. Pour revenir à vos résultats, l’onglet mémorise la dernière recherche consultée et le numéro de fiche. Ce raccourci est valable quinze minutes. Fermez l’onglet sur un appareil partagé.</p>
            <h3>Quand vous nous écrivez</h3>
            <p>Les formulaires et les espaces connectés utilisent des cookies techniques pour sécuriser votre session. Un identifiant temporaire sert à reconnaître une nouvelle tentative d’envoi. Les limites d’envoi utilisent une empreinte de connexion renouvelée chaque jour.</p>
            <p>Avec JavaScript, l’onglet peut garder un brouillon pendant 24&nbsp;heures après votre dernière saisie. L’envoi confirmé l’efface. Sur un appareil partagé, supprimez le brouillon ou fermez l’onglet avant de partir.</p>
        </section>

        <section class="ed-section" id="compte-et-ecoles">
            <h2>Votre compte et l’espace école</h2>
            <p>Votre adresse de connexion, votre identifiant et votre nom d’affichage servent à vous reconnaître et à vérifier vos accès. Le compte reste privé pendant son utilisation. Ouvrir un compte n’accorde aucun droit sur une école.</p>
            <p>Vous pouvez fermer votre compte vous-même, depuis « Mon compte ». Il n’ouvre plus rien tout de suite. Pendant 30&nbsp;jours, vous pouvez encore le rouvrir. Ensuite, votre nom, votre adresse et vos moyens de connexion sont effacés de notre base, au passage quotidien suivant. Les sauvegardes peuvent en garder une copie jusqu’à trente jours de plus.</p>
            <p>Les décisions prises pour une école restent avec leur date, sans votre nom. Une école garde aussi les notes et les documents de ses dossiers. Ce que vous avez écrit dans un message n’est pas modifié&nbsp;: il suit la durée de l’échange. La seule personne qui dirige une école doit d’abord faire nommer quelqu’un. Un relais règle d’abord ses relevés et ses paiements avec NTanova.</p>
            <p>Quand vous écrivez à une direction, les personnes habilitées pour le site lisent votre question dans leur espace et répondent dans votre compte. Le site ne joint automatiquement ni votre nom ni vos coordonnées. Vos questions à un même site y apparaissent réunies, pour se lire comme une conversation. Les informations que vous écrivez dans le texte sont visibles par la direction. Pour qu’une question soit retirée ou effacée, demandez-le à NTanova. Les échanges clos ou retirés sont effacés automatiquement 12&nbsp;mois après leur clôture ou leur retrait.</p>
            <p>Vous pouvez choisir l’option «&nbsp;Rester connecté&nbsp;» pendant 30&nbsp;jours pour les comptes visiteurs, écoles et relais. L’administration reste limitée à 2&nbsp;heures&nbsp;; la double vérification y est facultative, chacun peut l’activer dans son compte. Sur un téléphone partagé, déconnectez-vous de chaque espace privé avant de partir.</p>
        </section>

        <section class="ed-section" id="relais">
            <h2>Les relais</h2>
            <p>Le nom d’un relais n’apparaît jamais sur les fiches publiques. NTanova garde son prénom, son adresse de connexion et son identifiant pour vérifier le travail jusqu’à douze mois après la dernière fiche envoyée. Les relevés restent associés à l’école.</p>
            <p>Pour les paiements, les références de paiement mobile, le titulaire, les montants et les dates sont conservés dix ans. Les journaux techniques de dépannage de l’application relais sont conservés trois mois.</p>
        </section>
        <section class="ed-section" id="enfants">
            <h2>Les enfants</h2>
            <p>N’indiquez aucun nom d’enfant, document scolaire ou détail personnel dans les messages publics. Les relais ne doivent photographier aucun enfant sur les lieux. <a href="{{ route('methode') }}/#m-photos">Lire les règles relatives aux photos</a>.</p>
        </section>

        <section class="ed-section" id="droits">
            <h2>Vos droits</h2>
            <p>Vous pouvez demander à consulter, corriger, retirer ou effacer une information qui vous concerne. Nous vérifions avec vous le lien avec cette information. Nous ne demandons pas de pièce d’identité par défaut.</p>
            <ol class="ed-liste">
                <li>Indiquez la fiche ou l’école et ce qu’il faut revoir. Laissez un moyen de vous joindre pour le retrait.</li>
                <li>Une fois la demande vérifiée, NTanova s’engage à agir dans sa base sous sept jours et à demander la mise à jour du site sans attendre.</li>
                <li>Nous vous indiquons le résultat après l’avoir constaté en ligne. Les moteurs de recherche et les aperçus de liens peuvent garder des copies plus longtemps.</li>
            </ol>
            <div class="actions">
                <a class="bouton" href="{{ route('contribuer') }}/?type=retrait&amp;depuis=confidentialite">Demander un retrait</a>
                <a class="lien-icone" href="{{ route('contact') }}/?sujet=donnees&amp;depuis=confidentialite">Écrire à NTanova</a>
            </div>
            <p>Vous pouvez également adresser une réclamation à la Commission nationale pour la protection des données à caractère personnel (CNPD), à Brazzaville.</p>
            <p class="note">Textes de référence de la page du 25 novembre 2026&nbsp;— loi n°&nbsp;29-2019 du 10 octobre 2019, Journal officiel n°&nbsp;45-2019, et loi n°&nbsp;5-2025 du 29 mars 2025, Journal officiel n°&nbsp;15-2025. Articles 60 (suppression) et 65 (durée de conservation) de la loi n°&nbsp;29-2019 relus dans le Journal officiel le 27 décembre 2026.</p>
        </section>
    </article>
</x-public.page>
