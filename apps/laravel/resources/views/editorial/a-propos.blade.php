<x-public.page titre="À propos de NTanova, annuaire des écoles et formations au Congo"
    description="Découvrez comment NTanova aide chacun à chercher une école ou une formation en République du Congo, avec la contribution des relais et des directions."
    vitrine :assets="['resources/css/editorial.css']">
    <div class="ed-page">
        <header class="cadre ed-entree">
            <div>
                <p class="ed-kicker">À propos de NTanova</p>
                <h1 id="titre-a-propos">Trouver où apprendre au Congo</h1>
                <p>Où suivre des cours après le travail&nbsp;? Quelle école accueille les enfants près de chez vous&nbsp;? NTanova rassemble les informations qui aident à préparer une visite ou un appel.</p>
                <div class="actions">
                    <a class="bouton" href="{{ route('annuaire') }}/">Chercher une école ou une formation</a>
                    <a class="lien-icone" href="{{ route('orienter') }}/">Préparer la suite</a>
                </div>
            </div>
            <img src="/dessins/a-propos-personnages.svg" alt="" width="370" height="270">
        </header>
        <div class="ed-bande">
            <section class="cadre ed-section" id="a-mission" aria-labelledby="titre-mission">
                <h2 id="titre-mission">Notre mission</h2>
                <div class="ed-duo">
                    <div>
                        <h3>Pour vous ou pour un proche</h3>
                        <p>Comparez les niveaux, les lieux, les horaires et les frais lorsqu’ils sont publiés. Les dates et les sources vous aident à repérer les points à vérifier.</p>
                    </div>
                    <div>
                        <h3>Pour les établissements</h3>
                        <p>Une page par site permet de décrire ce qu’on y enseigne et de corriger les renseignements qui ont changé.</p>
                        <a class="lien-icone" href="{{ route('directions') }}/">Retrouver la page de mon école</a>
                    </div>
                </div>
            </section>
        </div>
        <div class="cadre ed-article">
            <section id="a-org" class="ed-section">
                <h2 id="ce-que-nous-faisons">Qui prépare les fiches&nbsp;?</h2>
                <p>Les relais relèvent des renseignements visibles depuis la rue et notent le jour de leur passage. Les directions peuvent compléter, confirmer ou demander le retrait de leur page. Chacun peut également signaler une école ou une erreur.</p>
                <p>L’équipe de NTanova relit ce qu’elle reçoit et décide de ce qui paraît. <a href="{{ route('methode') }}/">Voir notre méthode</a>.</p>
            </section>
            <section id="a-per" class="ed-section">
                <h2 id="ce-que-nous-publions">Notre périmètre</h2>
                <p>Notre annuaire s’étend à la République du Congo, de la crèche à l’enseignement supérieur et à la formation professionnelle, dans le public comme dans le privé.</p>
                <p>Il reste incomplet. Une école absente de la liste peut exister près de chez vous. <a href="{{ route('donnees') }}/#fiches">Consulter les chiffres par ville</a>.</p>
            </section>
            <section id="a-mod" class="ed-section">
                <h2 id="titre-mod">Comment le projet se finance</h2>
                <p>NTanova est une initiative indépendante, lancée sur fonds propres. Chacun peut consulter l’annuaire et s’orienter sans compte.</p>
                <p>Nous étudions des services payants que les écoles pourraient choisir pour communiquer ou alléger leur travail administratif. Leur utilité et leurs conditions sont à préciser avec les établissements.</p>
                <h3 id="titre-jamais">Ce qui ne s’achète pas</h3>
                <p>Une école ne peut acheter ni une place dans les résultats, ni une confirmation, ni l’effacement d’une remarque. NTanova ne classe pas la qualité des écoles et ne décide d’aucune admission.</p>
            </section>
            <section id="transparence" class="ed-section">
                <h2 id="titre-plus-loin">Pour aller plus loin</h2>
                <ul class="ed-raccourcis">
                    <li><a href="{{ route('contribuer') }}/">Contribuer à l’annuaire</a></li>
                    <li><a href="{{ route('contact') }}/">Contacter NTanova</a></li>
                    <li><a href="{{ route('confidentialite') }}/">Vos données personnelles</a></li>
                    <li><a href="{{ route('mentions-legales') }}/">Mentions légales</a></li>
                </ul>
            </section>
        </div>
    </div>
</x-public.page>
