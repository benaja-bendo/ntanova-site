<details class="or-parcours" id="o-parcours">
    <summary><h2 id="titre-parcours">Comprendre le parcours scolaire au Congo</h2></summary>
    <p>Repérez les passerelles vers l’enseignement technique et professionnel. Vérifiez les dates de concours et les conditions d’entrée auprès de l’établissement.</p>
    <div class="or-tronc">
        @include('editorial.niveau', ['niveau' => 'M', 'titre' => 'Maternelle', 'detail' => 'Avant le primaire'])
        <span aria-hidden="true">→</span>
        @include('editorial.niveau', ['niveau' => 'P', 'titre' => 'Primaire', 'detail' => 'Du CP1 au CM2 · 6 ans'])
        <span aria-hidden="true">→</span>
        <div><b>CEPE</b><span>CEP en projet</span></div>
    </div>
    <div class="or-voies">
        <div>
            <h3>Voie générale</h3>
            @include('editorial.niveau', ['niveau' => 'C', 'titre' => 'Collège général', 'detail' => 'De la 6e à la 3e · 4 ans'])
            <p class="or-diplome">BEPC</p>
            @include('editorial.niveau', ['niveau' => 'L', 'titre' => 'Lycée général', 'detail' => 'De la seconde à la terminale · 3 ans'])
            <p class="or-diplome">Bac général</p>
        </div>
        <div class="or-technique">
            <h3>Voie technique et professionnelle</h3>
            <div><b>Collège technique</b><span>Sur concours dès le niveau de 5e · 2 ans</span></div>
            <p class="or-diplome">BET</p>
            <div><b>Lycée technique ou professionnel</b><span>Sur concours avec le BEPC, accès direct avec le BET · 3 ans</span></div>
            <p class="or-diplome">Bac technique ou professionnel</p>
            @if($niveaux['T'])
                <a class="lien-icone" href="{{ \App\Support\AdressesPubliques::annuaire(['niveau' => 'T']) }}">Voir la voie technique · {{ $niveaux['T'] }} {{ $niveaux['T'] > 1 ? 'sites' : 'site' }}</a>
            @endif
        </div>
    </div>
    <div class="or-apres">
        @include('editorial.niveau', ['niveau' => 'S', 'titre' => 'Supérieur et formations', 'detail' => 'BTS, licence, master et autres cursus'])
        <div>
            <b>Apprendre un métier</b>
            <p>École professionnelle, centre de formation ou centre de métiers. Demandez le niveau requis, la part de pratique et le titre délivré.</p>
        </div>
    </div>
    <details id="sources-parcours">
        <summary>Sources et dates du parcours</summary>
        <p>Repères relus le 24 novembre 2026. Les séries, les filières ouvertes et le calendrier des concours restent à confirmer pour l’année choisie.</p>
        <ul class="or-sources">
            <li>Pour le collège technique et les deux lycées, voir les <a href="https://www.sgg.cg/JO/2017/congo-jo-2017-20.pdf">décrets n°&nbsp;2017-154, 2017-149 et 2017-148 du 10 mai 2017</a> au Journal officiel du 18 mai 2017 (PDF).</li>
            <li>Pour les établissements techniques et professionnels, voir le <a href="https://www.sgg.cg/textes-officiels/decrets/2025/congo-decret-2025-216.pdf">décret n°&nbsp;2025-216 du 4 juin 2025</a> (PDF) ou <a href="https://mibeko.fr/textes/decret-n-2025-216-du-4-juin-2025-determinant/article-2">lire l’article 2 sur Mibeko</a>.</li>
            <li>Le <a href="https://sgg.cg/ccm/compte-rendu-conseil-des-ministres1-du-20-janvier-2026.pdf">Conseil des ministres du 20 janvier 2026</a> (PDF) décrit la durée des études et un projet de réforme du primaire.</li>
            <li>Le <a href="https://sgg.cg/JO/2026/congo-jo-2026-45.pdf">Journal officiel du 5 novembre 2026</a> (PDF) cite encore la loi n°&nbsp;25-95 du 17 novembre 1995. NTanova n’en a pas relu le texte intégral.</li>
        </ul>
    </details>
</details>
