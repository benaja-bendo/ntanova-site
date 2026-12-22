@use(App\Support\AdressesPubliques)
@use(App\Support\Enseignement)

<x-public.page titre="S’orienter au Congo-Brazzaville, du primaire à la formation professionnelle"
    description="Repérez les étapes du parcours scolaire au Congo, explorez dix domaines et trouvez des formations à partir de six activités du quotidien."
    rubrique="orienter" :assets="['resources/css/editorial.css', 'resources/js/orientation.js']">
    <div class="ed-page">
        <header class="cadre ed-entree">
            <div>
                <p class="ed-kicker">S’orienter au Congo-Brazzaville</p>
                <h1 id="titre-orienter">Quelle suite pour vos études&nbsp;?</h1>
                <p>Pour vous ou pour un proche, partez de votre niveau actuel ou de ce que vous aimez faire.</p>
                <div class="actions">
                    <a class="bouton" href="#o-activites">Explorer mes goûts</a>
                    <a class="bouton secondaire" href="#o-parcours">Comprendre le parcours</a>
                </div>
            </div>
            <img src="/dessins/orienter-carrefour.svg" width="370" height="270" alt="">
        </header>

        <nav class="ed-liens" aria-label="Dans cette page">
            <div class="cadre">
                <a href="#o-situation">Votre situation</a>
                <a href="#o-parcours">Le parcours</a>
                <a href="#o-activites">Les activités</a>
                <a href="#o-domaines">Les domaines</a>
                <a href="#o-faq">Vos questions</a>
            </div>
        </nav>

        <div class="ed-bande">
            <section class="cadre ed-section" id="o-situation" aria-labelledby="titre-situation">
                <h2 id="titre-situation">Où en êtes-vous&nbsp;?</h2>
                @if($situations)
                    <p>Ouvrez une liste pour choisir une ville et regarder les formations de chaque site.</p>
                    <ul class="ed-situations">
                        @foreach($situations as [$titre, $detail, $nombre, $lien])
                            <li>
                                <a class="panneau" href="{{ $lien }}">
                                    <strong>{{ $titre }}</strong>
                                    <span>{{ $detail }}</span>
                                    <b>{{ $nombre }} {{ $nombre > 1 ? 'sites' : 'site' }} <span aria-hidden="true">→</span></b>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p>Les listes par situation se remplissent au fil des publications. Vous pouvez déjà consulter <a href="#o-parcours">les étapes de la scolarité</a> ou <a href="{{ route('annuaire') }}/">parcourir l’annuaire</a>.</p>
                @endif
            </section>
        </div>

        @include('editorial.parcours')
        @include('editorial.activites')

        <div class="ed-bande">
            <section class="ed-section cadre" id="o-domaines" aria-labelledby="titre-domaines">
                <h2 id="titre-domaines">Les dix grands domaines de formation</h2>
                <p>Chaque lien mène aux formations publiées. Un domaine sans fiche reste une piste à explorer auprès des écoles.</p>
                <ol class="ed-domaines">
                    @foreach($groupes as $groupe)
                        <li>
                            <img src="/dessins/domaine-{{ $groupe['code'] }}.svg" width="80" height="80" loading="lazy" alt="">
                            <div>
                                <h3>
                                    @if($groupe['lien'])
                                        <a href="{{ $groupe['lien'] }}">{{ $groupe['titre'] }}</a>
                                    @else
                                        {{ $groupe['titre'] }}
                                    @endif
                                </h3>
                                <p>{{ $groupe['exemples'] }}</p>
                                @if($groupe['lien'])
                                    <p class="ed-kicker">{{ $groupe['compte'] }} <span aria-hidden="true">→</span></p>
                                @else
                                    <p class="note">Aucune formation publiée pour le moment. <a href="{{ route('annuaire') }}/">Parcourir tout l’annuaire</a> · <a href="/contribuer/?type=manque">Signaler une école</a></p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
                <p class="note">Comptage du {{ Enseignement::date(now()) }}. NTanova rapproche les domaines de son annuaire des grands domaines de la CITE-F 2013 de l’UNESCO. Un site compte une seule fois dans chaque domaine.</p>
            </section>
        </div>

        <section class="ed-section cadre ed-article" id="o-faq" aria-labelledby="titre-faq">
            <h2 id="titre-faq">Les questions des familles, des élèves et des adultes</h2>
            <details>
                <summary>Le CEPE existe-t-il encore&nbsp;?</summary>
                <p>Le projet présenté en Conseil des ministres le 20 janvier 2026 prévoit un CEP avec contrôle continu au CM2. Au 24 novembre 2026, NTanova n’avait pas trouvé de texte publié confirmant cette réforme. Demandez à l’école les modalités de la session qui vous concerne.</p>
                <p><a href="#sources-parcours">Consulter les sources du parcours</a></p>
            </details>
            <details>
                <summary>Comment choisir entre la voie générale, technique et professionnelle&nbsp;?</summary>
                <p>Demandez à voir un emploi du temps, les travaux pratiques et un sujet d’examen. Comparez les matières, la durée des stages et les possibilités de poursuivre vos études après le diplôme.</p>
                <p><a href="#o-parcours">Repérer les passerelles après la 5e et le BEPC</a></p>
            </details>
            <details>
                <summary>Que vérifier avant d’inscrire un enfant&nbsp;?</summary>
                <p>Demandez le coût total de l’année, les pièces à fournir, le nombre d’élèves par classe, les horaires et la date de rentrée. Vérifiez le site exact, surtout si l’établissement a plusieurs adresses.</p>
            </details>
            <details>
                <summary>Comment savoir si une école ou un diplôme est reconnu&nbsp;?</summary>
                <p>Demandez la référence et la date de l’autorisation d’ouverture, ainsi que l’organisme qui délivre le diplôme. Faites confirmer ces renseignements par le ministère concerné.</p>
                <p><a href="{{ route('methode') }}/#references">Comprendre les références des fiches</a></p>
            </details>
            <details>
                <summary>Après le bac, comment comparer un BTS, une licence et une formation courte&nbsp;?</summary>
                <p>Partez du métier ou des études que vous envisagez. Demandez qui délivre le diplôme, ce que vous saurez faire à la sortie et si vous pourrez poursuivre ailleurs. Comparez ensuite la durée, les frais et les conditions d’entrée.</p>
                <p><a href="#o-domaines">Explorer les domaines</a></p>
            </details>
            <details>
                <summary>Je travaille. Puis-je reprendre une formation&nbsp;?</summary>
                <p>Vérifiez les jours de cours, l’heure de fin, les stages et les horaires d’examen. Ils peuvent différer d’un groupe à l’autre.</p>
                @foreach(['soir' => 'Cours du soir', 'weekend' => 'Cours du week-end'] as $rythme => $titre)
                    @if($rythmes[$rythme])
                        <p><a href="{{ AdressesPubliques::annuaire(['rythme' => $rythme]) }}">{{ $titre }} · {{ $rythmes[$rythme] }} {{ $rythmes[$rythme] > 1 ? 'sites' : 'site' }}</a></p>
                    @endif
                @endforeach
                @unless(array_sum($rythmes))
                    <p class="note">Nous n’avons encore recensé aucun cours du soir ou du week-end. Demandez directement à l’établissement.</p>
                @endunless
            </details>
            <details>
                <summary>Ces réponses sont-elles officielles&nbsp;?</summary>
                <p>Ces repères aident à préparer vos questions. Vérifiez les conditions d’admission et le calendrier auprès de l’école. Pour discuter de votre projet, adressez-vous à un enseignant ou à un conseiller d’orientation.</p>
            </details>
        </section>
    </div>
</x-public.page>
