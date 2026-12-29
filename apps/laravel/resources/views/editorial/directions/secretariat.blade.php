{{-- Un second besoin, distinct de la page : un seul problème montré, le reste à la demande. --}}
<div class="di-secretariat">
    <section class="cadre ed-section" id="e-outils" aria-labelledby="titre-outils">
        <img src="/dessins/outils-guichet.svg" width="520" height="400" alt="" loading="lazy">
        <div>
            <p class="ed-kicker">Avec votre secrétariat · À l’étude</p>
            <h2 id="titre-outils">Quel dossier vous fait perdre du temps&nbsp;?</h2>
            <p id="ou-exemple">Au guichet, comment distinguez-vous une demande reçue d’une place confirmée ?</p>
            <p>Décrivez la tâche, sa fréquence et son coût, sans nom d’élève ni pièce sensible. Aucune souscription.</p>
            <p><a class="bouton accent" href="{{ $contact('raconter', 'outils') }}">Décrire un besoin <x-public.icone nom="fleche"/></a></p>
            <details>
                <summary id="titre-conditions">Avant un essai, tout est écrit</summary>
                <p>Le service, les personnes autorisées, la durée de l’essai, le prix éventuel, la façon d’arrêter et de récupérer vos données se conviennent avant tout engagement.</p>
                <p>L’école encaisse elle-même, délivre ses reçus et décide des admissions. Seules les personnes autorisées voient un dossier privé. Une prestation ne donne aucune priorité dans les résultats.</p>
            </details>
        </div>
    </section>
</div>
