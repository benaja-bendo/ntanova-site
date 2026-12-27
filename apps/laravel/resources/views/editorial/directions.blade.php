<x-public.page titre="Pour les écoles du Congo-Brazzaville | Présenter et corriger sa page"
    description="Retrouvez la page de votre établissement, signalez un changement, proposez une école et accédez à votre espace de direction sur NTanova."
    rubrique="directions" :assets="['resources/css/editorial.css']">
    <div class="ed-page">
        <header class="cadre ed-entree">
            <div>
                <p class="ed-kicker">Pour les écoles et les centres de formation</p>
                <h1 id="titre-ecoles">Que voit-on de votre école&nbsp;?</h1>
                <p>Vérifiez l’adresse, les niveaux et les frais que consultent les familles. Commencez par retrouver votre site.</p>
                <form action="{{ route('annuaire') }}/" method="get" role="search" aria-label="Retrouver la page de mon école" class="ed-recherche">
                    <label for="ecoles-q">Nom de l’établissement ou numéro de page</label>
                    <div>
                        <input id="ecoles-q" type="search" name="q" maxlength="100" required pattern=".*\S.*" autocomplete="off" enterkeyhint="search">
                        <button class="bouton" type="submit">Rechercher</button>
                    </div>
                </form>
                <div class="actions">
                    <a class="lien-icone" href="/demo/fiche-ecole/">Voir un exemple de page</a>
                    <a class="lien-icone" href="#referencer">Mon école est absente</a>
                    <a class="lien-icone" href="{{ route('contact.liaison') }}/">J’ai un code de liaison</a>
                </div>
            </div>
            <img src="/dessins/ecole-directrice.svg" width="370" height="270" alt="">
        </header>

        <div class="ed-bande">
            <section class="cadre ed-section" aria-labelledby="titre-besoins">
                <h2 id="titre-besoins">Que souhaitez-vous faire&nbsp;?</h2>
                <div class="ed-cartes">
                    <article class="panneau">
                        <h3>Corriger la page publique</h3>
                        <p>Un nouveau repère, un tarif, un numéro qui change&nbsp;? Précisez le site concerné.</p>
                        <a class="lien-icone" href="#e-fiche">Mettre la page à jour</a>
                    </article>
                    <article class="panneau">
                        <h3>Accéder à mon espace</h3>
                        <p>Vous avez reçu une invitation&nbsp;? Connectez-vous avec le compte invité pour retrouver vos accès.</p>
                        <a class="lien-icone" href="{{ config('espaces.hotes') ? route('ecole.entree') : route('mon-compte') }}">Ouvrir mon espace école</a>
                    </article>
                    <article class="panneau">
                        <h3>Décrire un besoin</h3>
                        <p>Quels renseignements vous redemande-t-on&nbsp;? Qu’est-ce qui prend du temps au secrétariat&nbsp;?</p>
                        <a class="lien-icone" href="#e-outils">Voir un exemple et nous écrire</a>
                    </article>
                </div>
            </section>
        </div>

        <section class="cadre ed-section" id="e-fiche" aria-labelledby="titre-fiche">
            <h2 id="titre-fiche">Présenter et corriger sa page</h2>
            <div class="ed-duo">
                <div>
                    <ol class="ed-liste">
                        <li><b>Vérifiez le bon site.</b> Si votre établissement a plusieurs adresses, chacune peut avoir sa page et ses propres formations.</li>
                        <li><b>Signalez ce qui change.</b> Indiquez l’information concernée, la correction et sa date. Vous pouvez nous écrire sans compte.</li>
                        <li><b>Relisez la page publiée.</b> NTanova examine votre demande et vérifie les accords nécessaires avant publication. Contrôlez ensuite ce que voient les familles.</li>
                    </ol>
                    <div class="actions">
                        <a class="bouton" href="{{ route('contribuer') }}/?type=erreur&amp;depuis=pour-les-ecoles">Signaler une erreur</a>
                        <a class="lien-icone" href="{{ route('contact') }}/?sujet=ecole&amp;motif=completer&amp;depuis=pour-les-ecoles">Compléter ma page</a>
                    </div>
                </div>
                <aside class="panneau" id="referencer">
                    <h3 id="titre-referencer">Votre école manque dans l’annuaire&nbsp;?</h3>
                    <p>Indiquez son nom et sa localité, partout en République du Congo. Un repère aide à la retrouver. L’équipe décide de la publication après relecture.</p>
                    <a class="lien-icone" href="{{ route('contribuer') }}/?type=manque&amp;depuis=pour-les-ecoles">Proposer mon école</a>
                </aside>
            </div>

            <h3 id="titre-change">Ce que votre accord change</h3>
            <p>Une page peut déjà indiquer ce qui est visible depuis la rue, y compris le numéro de l’enseigne. Pour ajouter un autre contact, un tarif ou un mot de la direction, NTanova vérifie qui parle au nom de l’école et note l’accord daté pour l’information concernée.</p>
            <p>Un message permet d’engager la démarche. Il ne vaut ni accord de publication ni confirmation de la page. Une ligne modifiée demande un nouvel accord.</p>
            <ul class="ed-raccourcis">
                @foreach(['confirmer' => 'Confirmer ma page', 'frais' => 'Indiquer mes frais', 'photos' => 'Proposer des photos', 'mot' => 'Ajouter un mot de la direction'] as $motif => $titre)
                    <li><a href="{{ route('contact') }}/?sujet=ecole&amp;motif={{ $motif }}&amp;depuis=pour-les-ecoles">{{ $titre }}</a></li>
                @endforeach
            </ul>
        </section>

        <div class="ed-bande" id="e-com">
            <section class="cadre ed-section" aria-labelledby="titre-com">
                <h2 id="titre-com">Préparer une réponse à partager</h2>
                <p>Une information précise sur la page peut éviter plusieurs appels. Après publication, partagez le lien de la page ou celui de la formation concernée.</p>
                <div class="ed-duo ed-exemple">
                    <article class="panneau">
                        <p class="ed-kicker">Exemple fictif, avant</p>
                        <h3>«&nbsp;Cours du soir disponibles&nbsp;»</h3>
                        <p>Une personne qui travaille doit encore appeler pour connaître les jours et le lieu.</p>
                    </article>
                    <article class="panneau">
                        <p class="ed-kicker">Exemple fictif, après précision</p>
                        <h3>«&nbsp;Initiation à la comptabilité&nbsp;»</h3>
                        <p>Le mardi et le jeudi, de 18&nbsp;h à 20&nbsp;h, pendant trois mois. Les cours ont lieu à l’annexe, face au marché. Demandez la date de la prochaine session.</p>
                    </article>
                </div>
                <p><a class="lien-icone" href="{{ route('contact') }}/?sujet=ecole&amp;motif=prospectus&amp;depuis=pour-les-ecoles">Parler de mon prospectus avec NTanova</a></p>
            </section>
        </div>

        <section class="cadre ed-section" id="e-outils" aria-labelledby="titre-outils">
            <p class="ed-kicker">Pistes à l’étude</p>
            <h2 id="titre-outils">Qu’aimeriez-vous simplifier au secrétariat&nbsp;?</h2>
            <p id="titre-portes">Nous étudions des outils privés pour suivre les inscriptions, les frais et les reçus. Ces exemples servent à discuter de vos besoins. Aucune souscription n’est proposée ici.</p>
            <div class="ed-duo" id="ou-exemple">
                <article class="panneau">
                    <img src="/dessins/outil-inscriptions.svg" alt="" width="68" height="68" loading="lazy">
                    <h3 id="titre-cinq">Un dossier, cinq questions distinctes</h3>
                    <ol class="ed-liste" id="titre-tableau">
                        <li>La demande a-t-elle été reçue&nbsp;?</li>
                        <li>Quelles pièces manquent encore&nbsp;?</li>
                        <li>La place est-elle confirmée&nbsp;?</li>
                        <li>Quel montant a déjà été versé&nbsp;?</li>
                        <li>La famille a-t-elle reçu son justificatif&nbsp;?</li>
                    </ol>
                </article>
                <article class="panneau">
                    <img src="/dessins/outil-recus.svg" alt="" width="68" height="68" loading="lazy">
                    <h3 id="titre-016">Exemple fictif du dossier 016</h3>
                    <p id="titre-note">Le secrétariat note un versement de 15&nbsp;000&nbsp;F&nbsp;CFA pour une échéance de 25&nbsp;000&nbsp;F&nbsp;CFA.</p>
                    <p id="titre-recu">Le reçu de l’école indiquerait le montant versé et la date.</p>
                    <p id="titre-famille">La famille verrait un solde de 10&nbsp;000&nbsp;F&nbsp;CFA. La confirmation de la place reste une décision distincte.</p>
                </article>
            </div>
            <h3 id="titre-frais">Les frais publics et les comptes privés</h3>
            <p id="titre-regles">Un tarif publié renseigne sur le prix d’une formation. Seules les personnes autorisées ont accès au dossier privé. L’école garde la main sur les admissions, encaisse elle-même les versements et délivre ses reçus.</p>
            <h3 id="titre-conditions">Avant un essai, tout est écrit</h3>
            <p id="titre-avant">Avant tout engagement, il faut préciser ensemble le service, les personnes autorisées, la durée de l’essai, le prix éventuel et les modalités d’arrêt et de récupération des données.</p>
            <p id="titre-limites">Une école peut conserver sa page publique indépendamment des outils qu’elle choisit. Une prestation ne donne aucune priorité dans les résultats.</p>
            <div class="actions">
                <a class="bouton" href="{{ route('contact') }}/?sujet=outils&amp;motif=raconter&amp;depuis=pour-les-ecoles">Décrire un besoin à NTanova</a>
                <span class="note">Évitez les noms d’élèves et les documents réels.</span>
            </div>
        </section>

        <section class="cadre ed-section ed-article" aria-labelledby="titre-questions">
            <h2 id="titre-questions">Questions des directions</h2>
            <details>
                <summary>Qui peut répondre aux questions envoyées depuis notre page&nbsp;?</summary>
                <p>Si le bouton «&nbsp;Poser une question à l’école&nbsp;» est proposé, une direction habilitée pour le site reçoit la demande dans son espace. Sa réponse revient dans le compte de l’auteur. Aucune coordonnée du compte n’est jointe automatiquement.</p>
            </details>
            <details>
                <summary>Une inscription au site donne-t-elle accès à mon école&nbsp;?</summary>
                <p>Votre compte personnel et les droits sur l’établissement sont distincts. Un accès se donne par invitation, après vérification. Pour le demander, <a href="{{ route('contact') }}/?sujet=ecole&amp;motif=maj&amp;depuis=pour-les-ecoles">écrivez à NTanova</a>.</p>
            </details>
            <details>
                <summary>Comment retirer une photo ou un numéro&nbsp;?</summary>
                <p><a href="{{ route('contribuer') }}/?type=retrait&amp;depuis=pour-les-ecoles">Demandez le retrait</a> en indiquant la page et ce qu’il faut retirer. NTanova vous recontacte pour vérifier la demande.</p>
            </details>
            <details>
                <summary>Quelles photos pouvons-nous proposer&nbsp;?</summary>
                <p>Préparez des vues du lieu sans enfant présent ni personne reconnaissable. Le formulaire ne reçoit aucune pièce jointe. <a href="{{ route('methode') }}/#m-photos">Lire les règles des photos</a>.</p>
            </details>
        </section>
    </div>
</x-public.page>
