<x-public.page titre="Guide des relais et contributeurs" description="Comment relever une école et transmettre les informations à NTanova au Congo-Brazzaville." :indexable="false" vitrine :assets="['resources/css/editorial.css']">
    <div class="ed-page">
        <header class="cadre ed-entree">
            <div>
                <p class="ed-kicker">Congo-Brazzaville</p>
                <h1>Guide des relais et contributeurs</h1>
                <p>Vous connaissez une école ou un centre de formation qui manque dans l’annuaire ? Vous pouvez le signaler, même sans être relais.</p>
                <div class="actions"><a class="bouton" href="/contribuer/?type=manque">Signaler une école</a><a class="lien-icone" href="/relais/">Espace relais</a></div>
            </div>
            <img src="/dessins/a-propos-personnages.svg" alt="" width="370" height="270">
        </header>
        <div class="ed-bande">
            <section class="cadre ed-section">
                <h2>Sur le terrain</h2>
                <p>Vous pouvez relever les établissements partout en République du Congo. Votre secteur est un conseil. Notez le site précis, même si une autre adresse de la même école figure déjà dans l’annuaire.</p>
                <h3>Pour vous présenter</h3>
                <p>« Bonjour, je contribue à l’annuaire NTanova. Je voudrais vérifier le nom de votre établissement, les niveaux proposés ici et un repère pour trouver l’entrée. »</p>
                <p>Respectez un refus. Ne promettez ni publication, ni délai, ni avantage. Ne demandez pas de listes d’élèves, de pièces d’identité ou de documents privés.</p>
            </section>
        </div>
        <section class="cadre ed-section">
            <h2>Préparer le relevé</h2>
            <p>Vérifiez les doublons. Recopiez le nom de l’enseigne, la ville et le quartier. Indiquez un repère qu’une personne à pied pourra reconnaître. Relevez l’entrée sur place quand c’est possible.</p>
            <p>Précisez le type d’établissement, les niveaux et les formations que vous avez pu vérifier. En cas de doute, laissez l’information à compléter.</p>
            <p>Demandez l’accord avant une photo. Cadrez l’enseigne seule, sans enfant, passant ni document. Distinguez le numéro écrit sur l’enseigne d’un numéro confié pour le suivi. Demandez l’accord de la personne avant de transmettre un contact privé.</p>
            <details>
                <summary>Voir les écrans de saisie du guide précédent</summary>
                <p>Ces illustrations donnent les étapes du relevé. Les libellés de votre application peuvent avoir changé.</p>
                @foreach(['ajouter-1'=>'Identifier l’école','ajouter-2'=>'Préciser les enseignements','ajouter-3'=>'Relire et envoyer'] as $image=>$titre)
                    <h3>{{ $titre }}</h3>
                    <img width="260" loading="lazy" src="/guide-relais/captures/{{ $image }}.webp" alt="Ancien écran du relevé">
                @endforeach
            </details>
        </section>
        <section class="cadre ed-section">
            <h2>Après l’envoi</h2>
            <p>Vérifiez que le relevé est bien transmis une fois le réseau revenu. NTanova examine les informations et peut vous demander une correction. Un relevé accepté ne publie pas automatiquement la fiche.</p>
            <p>Pour votre premier passage, choisissez un établissement facile à retrouver et vérifiez le retour de l’équipe avant de multiplier les relevés.</p>
            <a class="lien-icone" href="/contact/">Contacter NTanova</a>
        </section>
    </div>
</x-public.page>
