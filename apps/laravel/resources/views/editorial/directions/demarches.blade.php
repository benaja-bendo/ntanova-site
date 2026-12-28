{{-- Deux gestes à ne pas confondre : tenir sa page demande un accès vérifié, la signaler ne demande rien. --}}
<section class="cadre ed-section" id="e-fiche" aria-labelledby="titre-fiche">
    <h2 id="titre-fiche">Votre école a déjà une page&nbsp;?</h2>
    <p>Corriger une information ne demande aucun compte. Tenir la page vous-même demande un accès, ouvert après vérification.</p>
    <div class="di-demarches">
        <div>
            <h3>Je dirige cette école</h3>
            <x-orientation.ligne href="#ecoles-q" icone="batiment" titre="Je représente cette école" detail="Retrouvez sa page, puis demandez l’accès tout en bas"/>
            <x-orientation.ligne :href="route('representation.index')" icone="liste" titre="Suivre ma demande d’accès" detail="NTanova vérifie qui vous êtes avant d’ouvrir un accès"/>
            <x-orientation.ligne :href="route('mon-compte').'#invitations'" icone="message" titre="Répondre à une invitation" detail="Avec le compte de l’adresse invitée"/>
            <x-orientation.ligne :href="route('contact.liaison').'/'" icone="acces" titre="J’ai un code de liaison" detail="Pour relire votre page avec NTanova. Il n’ouvre aucun accès"/>
        </div>
        <div id="referencer">
            <h3 id="titre-referencer">Je signale, sans compte</h3>
            <x-orientation.ligne :href="$contribuer('erreur')" icone="crayon" titre="Proposer une correction" detail="Adresse, frais, formation ou numéro"/>
            <x-orientation.ligne :href="$contribuer('manque')" icone="alerte" titre="Mon école est absente" detail="Son nom, sa ville et un repère. NTanova décide après relecture"/>
            <x-orientation.ligne :href="$contribuer('retrait')" icone="fermer" titre="Demander un retrait" detail="Une photo, un numéro ou une page"/>
        </div>
    </div>

    <details id="titre-change">
        <summary>Ce que votre accord change</summary>
        <p>Une page peut déjà indiquer ce qui est visible depuis la rue, y compris le numéro de l’enseigne. Pour ajouter un autre contact, un tarif ou un mot de la direction, NTanova vérifie qui parle au nom de l’école et note l’accord daté pour l’information concernée.</p>
        <p>Un message permet d’engager la démarche. Il ne vaut ni accord de publication ni confirmation de la page. Une ligne modifiée demande un nouvel accord.</p>
        <ul class="ed-raccourcis">
            @foreach(['completer' => 'Compléter ma page', 'confirmer' => 'Confirmer ma page', 'frais' => 'Indiquer mes frais', 'photos' => 'Proposer des photos', 'mot' => 'Ajouter un mot de la direction'] as $motif => $titre)
                <li><a href="{{ $contact($motif) }}">{{ $titre }}</a></li>
            @endforeach
        </ul>
    </details>
    <details>
        <summary>Comment une correction est publiée</summary>
        <ol class="ed-liste">
            <li><b>Vérifiez le bon site.</b> Si votre établissement a plusieurs adresses, chacune peut avoir sa page et ses propres formations.</li>
            <li><b>Signalez ce qui change.</b> Indiquez l’information concernée, la correction et sa date.</li>
            <li><b>Relisez la page publiée.</b> NTanova examine la demande et vérifie les accords nécessaires avant publication. Contrôlez ensuite ce que voient les familles.</li>
        </ol>
    </details>
    <details id="e-com">
        <summary id="titre-com">Vous avez un prospectus&nbsp;? Voici ce qu’une page précise</summary>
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
        <p><a class="lien-icone" href="{{ $contact('prospectus') }}">Parler de mon prospectus avec NTanova</a></p>
    </details>
</section>
