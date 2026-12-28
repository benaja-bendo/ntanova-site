@use(App\Support\AdressesPubliques)
@use(App\Support\Enseignement)

<x-public.page vitrine titre="S’orienter au Congo-Brazzaville, du primaire à la formation professionnelle"
    description="Partez de ce que vous aimez faire, de votre niveau ou d’un domaine, et trouvez où vous former au Congo-Brazzaville."
    rubrique="orienter" :assets="['resources/css/orientation.css', 'resources/js/orientation.js']" data-reprise>
    <x-orientation.intro titre="Quelle voie choisir ?" courant="S’orienter">
        <p>Partez de <a href="#o-activites">vos goûts</a>, de <a href="#o-situation">votre niveau d’études</a> ou des <a href="#o-domaines">domaines de formation</a>.</p>
        <x-slot:image>
            <img src="/build/assets/orientation/boussole.webp" width="490" height="327" alt="" fetchpriority="high">
        </x-slot:image>
    </x-orientation.intro>

    <div class="cadre or-portes">
        <x-public.pistes :pistes="[
            ['voie', 'Trouver ma voie', 'À partir de mes goûts', '#o-activites'],
            ['enfant', 'Pour un enfant', 'De la maternelle au lycée', '/orienter/pour-un-enfant/'],
            ['bac', 'Après le bac', 'BTS, licence, master', '/orienter/apres-le-bac/'],
            ['metiers', 'Me former', 'Langues et métiers', '/orienter/me-former/'],
        ]"/>
    </div>

    @include('editorial.activites')

    <div class="cadre or-colonnes or-bloc">
        <section id="o-situation" aria-labelledby="titre-situation" tabindex="-1">
            <h2 id="titre-situation">Les étapes de la scolarité</h2>
            @if($situations)
                <ul class="or-lignes">
                    @foreach($situations as $situation)
                        <li>
                            @if($situation['choix'][0]['libelle'] === null)
                                <x-orientation.ligne :href="$situation['choix'][0]['lien']" :titre="$situation['titre']" :icone="$situation['icone']"
                                    :detail="$situation['detail'].' · '.Enseignement::nombre($situation['choix'][0]['sites'], 'site', 'sites')"/>
                            @else
                                <div class="or-ligne or-rythmes">
                                    <x-public.icone :nom="$situation['icone']"/>
                                    <span>
                                        <strong>{{ $situation['titre'] }}</strong>
                                        <span>
                                            @foreach($situation['choix'] as $choix)
                                                <a href="{{ $choix['lien'] }}">{{ $choix['libelle'] }} · {{ Enseignement::nombre($choix['sites'], 'site', 'sites') }}</a>
                                            @endforeach
                                        </span>
                                    </span>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @else
                <p>Les listes par étape se remplissent au fil des publications. Vous pouvez déjà <a href="{{ AdressesPubliques::annuaire() }}">parcourir l’annuaire</a>.</p>
            @endif
        </section>

        <aside class="or-panneau" id="o-domaines" aria-labelledby="titre-domaines" tabindex="-1">
            <h2 id="titre-domaines">Explorer les domaines</h2>
            <ul class="or-lignes">
                @foreach($domaines as $slug => $domaine)
                    <li>
                        <x-orientation.ligne :href="route('orienter.domaine', $slug).'/'" :titre="$domaine['titre']"
                            :detail="$domaine['sites'] ? Enseignement::nombre($domaine['sites'], 'site', 'sites') : null"/>
                    </li>
                @endforeach
            </ul>
            <a class="lien-icone" href="{{ route('orienter.domaines') }}/">Voir tous les domaines <x-public.icone nom="fleche"/></a>
        </aside>
    </div>

    <div class="cadre or-suite">
        @include('editorial.parcours')

        <section id="o-faq" aria-labelledby="titre-faq" tabindex="-1">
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
                <p><a href="{{ route('orienter.domaines') }}/">Explorer les domaines</a></p>
            </details>
            <details>
                <summary>Je travaille. Puis-je reprendre une formation&nbsp;?</summary>
                <p>Vérifiez les jours de cours, l’heure de fin, les stages et les horaires d’examen. Ils peuvent différer d’un groupe à l’autre.</p>
                @foreach(['soir' => 'Cours du soir', 'weekend' => 'Cours du week-end'] as $rythme => $titre)
                    @if($rythmes[$rythme])
                        <p><a href="{{ AdressesPubliques::annuaire(['rythme' => $rythme]) }}">{{ $titre }} · {{ Enseignement::nombre($rythmes[$rythme], 'site', 'sites') }}</a></p>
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
