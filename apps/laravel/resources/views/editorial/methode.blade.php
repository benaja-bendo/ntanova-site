@use('App\Enums\NiveauPage')
<x-public.page titre="Fiabilité des informations sur les écoles | Notre méthode"
    description="Apprenez à lire les dates, les mentions, les tarifs et les photos d’une fiche NTanova. Découvrez comment corriger une erreur ou demander un retrait."
    vitrine :assets="['resources/css/editorial.css']">
    <div class="ed-page">
        <header class="cadre ed-entree">
            <div>
                <p class="ed-kicker">Notre méthode</p>
                <h1 id="titre-methode">D’où viennent les informations d’une fiche&nbsp;?</h1>
                <p>Une visite confirme une adresse à une date donnée. Pour les places disponibles, contactez l’école.</p>
                <div class="actions">
                    <a class="bouton" href="#m-mentions">Comprendre les mentions</a>
                    <a class="lien-icone" href="#m-corriger">Faire corriger une fiche</a>
                </div>
            </div>
            <img class="papier-mention" src="/build/assets/papillon.webp" alt="" width="390" height="260">
        </header>
        <nav class="ed-liens" aria-label="Dans cette page">
            <div class="cadre">
                <a href="#m-entrees">Les sources</a>
                <a href="#m-mentions">Les mentions</a>
                <a href="#m-champs">Les informations</a>
                <a href="#m-photos">Les photos</a>
                <a href="#m-frais">Les frais</a>
                <a href="#m-corriger">Les corrections</a>
            </div>
        </nav>

        <div class="ed-bande">
            <section id="m-entrees" class="cadre ed-section">
                <h2 id="titre-entrees">Qui fournit les informations ?</h2>
                <p>Les informations viennent des relais, des établissements et des recherches de NTanova au Congo-Brazzaville.</p>
                <p>L’<a href="https://annuaire.meppsa.cg/" rel="noreferrer">annuaire e-MEPPSA</a> du ministère permet de repérer des écoles dans les localités où nos relais ne sont pas encore passés. La mention « Adresse à confirmer » invite à vérifier l’emplacement avant le départ. Une école peut apparaître dans la liste sans point sur la carte.</p>
                <p>Chaque adresse a sa propre page. NTanova vérifie les sources et recherche les doublons.</p>
            </section>
        </div>

        <section id="m-mentions" class="cadre ed-section">
            <h2 id="mentions">Qui tient la page ?</h2>
            <div class="mentions-illustrees">
                @foreach(NiveauPage::cases() as $niveau)
                    <article>
                        <span class="gravure gravure-{{ $niveau->value }}" aria-hidden="true"></span>
                        <div>
                            <h3><x-niveau :niveau="$niveau"/></h3>
                            <p>{{ $niveau->explication() }}</p>
                        </div>
                    </article>
                @endforeach
            </div>
            <p>La date de visite reste distincte de la confirmation. Aucune mention ne s’achète ni ne vaut un agrément ou une note.</p>
            <details>
                <summary>Quand la mention change-t-elle ?</summary>
                <p>L’école conserve sa mention lorsqu’elle modifie sa page. Si NTanova change une information sans son accord, elle doit confirmer de nouveau. Un retrait de photo ou de numéro ne change pas la mention.</p>
                <a href="{{ route('donnees') }}/#mentions">Voir les chiffres de l’annuaire</a>
            </details>
        </section>

        <div class="cadre ed-article">
            <section class="ed-section" id="m-champs">
                <h2 id="informations">Que vérifier sur place ou par téléphone&nbsp;?</h2>
                <dl class="ed-regles">
                    <dt>Nom et site</dt>
                    <dd>Le nom peut venir de l’enseigne, d’un document ou de l’établissement. Le numéro à six chiffres identifie le site dans l’annuaire. Confirmez l’adresse si plusieurs sites portent le même nom.</dd>
                    <dt id="position">Position et repère</dt>
                    <dd>Le point peut être relevé par un relais, communiqué par l’école ou placé à partir d’une carte. Vérifiez la rue, l’entrée et le repère avant le trajet.</dd>
                    <dt>Niveaux, formations et horaires</dt>
                    <dd>Ils peuvent provenir d’une enseigne, d’un prospectus ou d’une déclaration. Demandez les classes réellement ouvertes cette année, les conditions d’entrée et les jours de cours.</dd>
                    <dt>Numéro de téléphone</dt>
                    <dd>Un contact que la direction autorise à publier porte la date de cet accord. À défaut, un numéro visible sur l’enseigne peut être affiché. Vérifiez qui répond avant de transmettre une information personnelle.</dd>
                    <dt>Mot de la direction et équipements</dt>
                    <dd>Les propos de la direction lui appartiennent. Pour un équipement, demandez si les élèves de la formation visée peuvent l’utiliser et à quelle fréquence.</dd>
                </dl>
                <h3 id="references">Les références officielles et l’agrément</h3>
                <p>Une fiche peut citer une référence d’autorisation ou d’agrément. Demandez le document, vérifiez l’adresse et la formation qu’il vise et faites-le confirmer par le ministère concerné. NTanova n’accorde aucun agrément.</p>
            </section>

            <section class="ed-section" id="m-photos">
                <h2 id="titre-photos">Ce que les photos peuvent montrer</h2>
                <p>NTanova examine chaque image avant de la publier. Une façade, une enseigne ou une salle vide peuvent aider à reconnaître le lieu.</p>
                <p>Les relais ne doivent photographier aucun enfant présent sur les lieux. Une personne reconnaissable empêche la publication de la photo. Une illustration ou un portrait déjà imprimé sur l’enseigne peut rester visible.</p>
                <p>Les pièces justificatives privées et les photos écartées restent hors de l’annuaire. <a href="{{ route('contribuer') }}/?type=retrait&amp;depuis=fiabilite">Demander le retrait d’une photo</a>.</p>
            </section>

            <section class="ed-section" id="m-frais">
                <h2 id="titre-frais">Les frais publics et les comptes privés</h2>
                <p>Les frais publiés indiquent le niveau ou la formation, le montant en francs CFA, la période et la date de l’accord de l’école. Un changement demande un nouvel accord.</p>
                <p>Vérifiez les frais d’inscription, les autres dépenses et le nombre d’échéances pour obtenir un total annuel. Les versements d’une famille et ses reçus restent privés. NTanova n’encaisse pas les frais de scolarité.</p>
            </section>

            <section class="ed-section" id="jamais-achete">
                <h2 id="titre-jamais">Ce qui ne s’achète pas</h2>
                <p>Ni une mention, ni une meilleure position dans la liste, ni le traitement privilégié d’une correction ne sont à vendre. Une prestation de communication éventuelle reste distincte de la vérification des informations.</p>
            </section>

            <section class="ed-section" id="m-corriger">
                <h2 id="dater-corriger">Dates et corrections</h2>
                <p id="limites">Une date indique quand une information a été relevée, déclarée ou confirmée. L’annuaire reste incomplet et l’information peut avoir changé depuis.</p>
                <p>Signalez la fiche, le point à revoir et ce qui vous permet de le corriger. Après vérification, NTanova décide de la mise à jour. Pour retirer une information vous concernant, <a href="{{ route('confidentialite') }}/#droits">consultez les étapes et délais</a>.</p>
                <div class="actions">
                    <a class="bouton" href="{{ route('contribuer') }}/?type=erreur&amp;depuis=fiabilite">Signaler une erreur</a>
                    <a class="lien-icone" href="{{ route('contribuer') }}/?type=retrait&amp;depuis=fiabilite">Demander un retrait</a>
                </div>
            </section>
        </div>
    </div>
</x-public.page>
