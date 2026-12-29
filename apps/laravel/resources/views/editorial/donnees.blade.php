@use(App\Support\AdressesPubliques)
@use(App\Support\Enseignement)

<x-public.page titre="Données de l’annuaire des écoles du Congo-Brazzaville"
    description="Consultez le nombre de sites publiés par ville et par niveau, les dates de passage sur place et les conditions de réutilisation des données de NTanova."
    vitrine :assets="['resources/css/editorial.css']">
    <div class="ed-page">
        <header class="cadre ed-entree">
            <div>
                <p class="ed-kicker">Données de l’annuaire · {{ $jour }}</p>
                <h1 id="titre-donnees">Ce que NTanova a publié</h1>
                <p>Chaque fiche correspond à un site. Un établissement avec deux adresses peut compter deux fois. Ces chiffres décrivent l’annuaire et ne mesurent pas la couverture du pays.</p>
            </div>
        </header>
        <div class="ed-bande">
            <section id="fiches" class="cadre ed-section">
                <h2 id="titre-fiches">Fiches publiées</h2>
                <dl class="ed-chiffres">
                    @foreach(['Sites' => $statistiques->total, 'Établissements' => $statistiques->etablissements, 'Formations' => $formations, 'Sites situés sur la carte' => $statistiques->places] as $titre => $nombre)
                        <div><dt>{{ $titre }}</dt><dd>{{ number_format($nombre, 0, ',', ' ') }}</dd></div>
                    @endforeach
                </dl>
                @if($villes->isNotEmpty())
                    <h3>Par ville</h3>
                    <dl class="ed-comptes">
                        @foreach($villes as $ville)
                            <div>
                                <dt>
                                    @if($ville->city)
                                        <a href="{{ AdressesPubliques::annuaire(['ville' => $ville->city]) }}">{{ $ville->city }}</a>
                                    @else
                                        Ville non renseignée
                                    @endif
                                </dt>
                                <dd>{{ $ville->total }} {{ $ville->total > 1 ? 'sites' : 'site' }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @else
                    <p>Aucune fiche n’est encore publiée. <a href="{{ route('contribuer') }}/?type=manque">Proposer une école</a>.</p>
                @endif
            </section>
        </div>
        <div class="cadre ed-article">
            <section class="ed-section" id="cycles">
                <h2 id="titre-cycles">Par niveau d’enseignement</h2>
                <p>Un même site peut proposer plusieurs niveaux. Chaque ligne le compte au plus une fois. Les lignes ne s’additionnent donc pas.</p>
                <dl class="ed-comptes">
                    @foreach(['M'=>'Crèche et maternelle', 'P'=>'Primaire', 'C'=>'Collège', 'L'=>'Lycée', 'T'=>'Technique', 'S'=>'Supérieur et autres formations'] as $niveau => $nom)
                        <div>
                            <dt>
                                @if($niveaux[$niveau])
                                    <a href="{{ AdressesPubliques::annuaire(['niveau' => $niveau]) }}">{{ $nom }}</a>
                                @else
                                    {{ $nom }}
                                @endif
                            </dt>
                            <dd>{{ $niveaux[$niveau] }} {{ $niveaux[$niveau] > 1 ? 'sites' : 'site' }}</dd>
                        </div>
                    @endforeach
                </dl>
            </section>
            <section class="ed-section" id="mentions">
                <h2 id="preuves">Origine des renseignements</h2>
                <dl class="ed-comptes">
                    <div><dt>Sites avec passage daté sur place</dt><dd>{{ $statistiques->passages }}</dd></div>
                    <div><dt>Sites déclarés par leur établissement</dt><dd>{{ $statistiques->declarations }}</dd></div>
                    <div><dt>Positions relevées sur place</dt><dd>{{ $statistiques->situes_sur_place }}</dd></div>
                </dl>
                <p>Un passage et une déclaration peuvent concerner le même site. Le oui de l’école à sa page est encore autre chose. <a href="{{ route('methode') }}/#mentions">Lire les quatre niveaux</a>.</p>
            </section>
            <section class="ed-section" id="fraicheur">
                <h2 id="titre-dates">Les dates</h2>
                @if($statistiques->dernier_passage)
                    <p>Le dernier passage sur place documenté parmi les fiches publiques date du <strong>{{ Enseignement::date($statistiques->dernier_passage) }}</strong>.</p>
                @else
                    <p>Les fiches publiques ne mentionnent encore aucun passage daté sur place.</p>
                @endif
                <p>Le comptage du {{ $jour }} ne change pas la date des renseignements. Consultez chaque fiche pour savoir quand ses informations ont été vérifiées.</p>
            </section>
            <section class="ed-section" id="photos-references">
                <h2 id="titre-photos">Photos et références</h2>
                <dl class="ed-comptes">
                    <div><dt>Fiches avec au moins une photo publiée du site</dt><dd>{{ $photos }}</dd></div>
                    <div><dt>Fiches citant une référence officielle</dt><dd>{{ $statistiques->references }}</dd></div>
                </dl>
                <p>Ce dernier chiffre compte des citations. On ne peut en déduire le nombre d’écoles agréées. <a href="{{ route('methode') }}/#references">Comment vérifier une référence</a>.</p>
            </section>
            <section class="ed-section" id="export">
                <h2 id="titre-export">Le jeu complet, sur demande</h2>
                <p>Les ministères, chercheurs et partenaires peuvent demander une convention pour recevoir les fiches publiques, leurs identifiants à six chiffres, leurs mentions et leurs dates, aux formats CSV et GeoJSON. Les renseignements privés restent exclus.</p>
                <p>Les données des écoles et les zones géographiques sont fournies séparément. Précisez votre organisme, l’usage prévu et les informations recherchées.</p>
                <div class="actions"><a class="bouton" href="{{ route('contact') }}/?sujet=donnees">Demander le jeu complet</a></div>
            </section>
            <section class="ed-section" id="conditions">
                <h2 id="titre-conditions">Conditions d’utilisation</h2>
                <p>Vous pouvez consulter les fiches, partager leurs liens et citer une fiche ou un chiffre en mentionnant «&nbsp;NTanova, ntanova.com, données du {{ $jour }}&nbsp;».</p>
                <h3>Réutilisation des données de NTanova</h3>
                <p>Les conditions s’appliquent aussi aux données chargées par le navigateur pour consulter la carte et les fiches. Sans convention écrite avec NTanova, vous ne pouvez pas effectuer de copie systématique ou automatique pour republier, revendre ou constituer une autre base.</p>
                <p>N’utilisez pas les numéros pour du démarchage commercial. Ne présentez pas NTanova comme un service de l’État ni les fiches comme validées par une administration. N’attribuez pas à NTanova des données modifiées.</p>
                <h3>Établissements recensés par le ministère</h3>
                <p>Pour repérer des établissements, NTanova utilise aussi l’<a href="https://annuaire.meppsa.cg/" rel="noreferrer">annuaire e-MEPPSA</a>. Les conditions ci-dessus portent sur le travail de NTanova. Seul l’éditeur de la source peut préciser les conditions de réutilisation de son annuaire.</p>
                <p>La présence d’une école dans cet annuaire ne vaut ni visite sur place ni validation de la fiche NTanova par le ministère ou par l’école. <a href="{{ route('methode') }}/#m-corriger">Signaler une erreur ou une fermeture</a>.</p>
                <h3>Limites géographiques</h3>
                <p>Les limites de quartiers, d’arrondissements et de villes issues d’OpenStreetMap restent réutilisables selon leur propre licence, y compris après simplification. © Les contributeurs d’<a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>, sous licence <a href="https://opendatacommons.org/licenses/odbl/1-0/">ODbL 1.0</a>. Conservez le crédit et la même licence pour une base dérivée.</p>
                <h3>Limites des données</h3>
                <p>NTanova ne garantit ni l’exhaustivité ni l’exactitude des informations à une date donnée. Avant toute décision, vérifiez-les auprès de l’établissement.</p>
            </section>
        </div>
    </div>
</x-public.page>
