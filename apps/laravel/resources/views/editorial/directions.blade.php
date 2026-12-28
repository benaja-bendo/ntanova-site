@php
    $espace = config('espaces.hotes') ? route('ecole.entree') : route('mon-compte');
    $contribuer = fn (string $type): string => route('contribuer').'/?type='.$type.'&depuis=pour-les-ecoles';
@endphp
<x-public.page vitrine titre="Pour les écoles du Congo-Brazzaville | Présenter et corriger sa page"
    description="Retrouvez la page de votre établissement, signalez un changement, proposez une école et accédez à votre espace de direction sur NTanova."
    rubrique="directions" :assets="['resources/css/recherche.css', 'resources/css/editorial.css', 'resources/css/orientation.css', 'resources/css/directions.css']">
    <div class="ed-page">
        <div class="di-tete">
            <header class="cadre di-entree">
                <h1 id="titre-ecoles">Retrouvez la page de votre école</h1>
                <img src="/dessins/ecole-directrice.svg" width="370" height="270" alt="">
                <p>Vérifiez l’adresse, les formations et les frais que voient les familles.</p>
                <form action="{{ route('annuaire') }}/" method="get" role="search" aria-label="Retrouver la page de mon école">
                    <div class="capsule">
                        <label for="ecoles-q">Nom de l’établissement ou numéro de fiche
                            <span class="champ-icone">
                                <x-public.icone nom="recherche"/>
                                <input id="ecoles-q" type="search" name="q" maxlength="100" required pattern=".*\S.*" placeholder="Nom, sigle ou six chiffres" autocomplete="off" enterkeyhint="search">
                            </span>
                        </label>
                        <button class="bouton accent" type="submit">Rechercher <x-public.icone nom="fleche"/></button>
                    </div>
                </form>
                <nav class="di-acces" aria-label="Accès des directions">
                    <a class="or-ligne" href="{{ $espace }}">
                        <x-public.icone nom="acces"/>
                        <span><strong>Accéder à mon espace</strong><small>Réservé aux personnes déjà invitées par une école</small></span>
                        <x-public.icone nom="chevron"/>
                    </a>
                </nav>
            </header>
        </div>

        <section class="cadre ed-section" aria-labelledby="titre-besoins">
            <h2 id="titre-besoins">Que souhaitez-vous faire&nbsp;?</h2>
            {{-- Trois démarches à ne pas confondre : un accès déjà ouvert, une demande d’accès, un simple signalement. --}}
            <div class="di-demarches">
                <div>
                    <h3>J’ai reçu une invitation ou un code</h3>
                    <x-orientation.ligne :href="route('mon-compte').'#invitations'" icone="message" titre="Répondre à une invitation" detail="Avec le compte de l’adresse invitée"/>
                    <x-orientation.ligne :href="route('contact.liaison').'/'" icone="acces" titre="J’ai un code de liaison" detail="Pour relire votre page avec NTanova. Il n’ouvre aucun accès"/>
                </div>
                <div>
                    <h3>Je dirige cette école</h3>
                    <x-orientation.ligne href="#ecoles-q" icone="batiment" titre="Je représente cette école" detail="Retrouvez sa page, puis demandez l’accès tout en bas"/>
                    <x-orientation.ligne :href="route('representation.index')" icone="liste" titre="Suivre ma demande d’accès" detail="NTanova vérifie qui vous êtes avant d’ouvrir un accès"/>
                </div>
                <div>
                    <h3>Je signale, sans compte</h3>
                    <x-orientation.ligne :href="$contribuer('erreur')" icone="crayon" titre="Proposer une correction" detail="Adresse, frais, formation ou numéro"/>
                    <x-orientation.ligne :href="$contribuer('manque')" icone="alerte" titre="Mon école est absente" detail="Son nom, sa ville et un repère suffisent"/>
                    <x-orientation.ligne :href="$contribuer('retrait')" icone="fermer" titre="Demander un retrait" detail="Une photo, un numéro ou une page"/>
                </div>
            </div>
            <p class="di-exemple"><a class="lien-icone" href="/demo/fiche-ecole/"><x-public.icone nom="oeil"/>Voir un exemple de page</a></p>
        </section>

        <div class="ed-bande">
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
        </div>

        <div id="e-com">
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

        <div class="ed-bande">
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
        </div>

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
