<x-public.page vitrine titre="Exemple de fiche d’école" description="Découvrez comment préparer une visite à partir d’une fiche fictive." :indexable="false" :assets="['resources/css/fiche.css']">
    <article class="fiche">
        <div class="cadre"><p class="alerte"><strong>Fiche de démonstration.</strong> Cette école est inventée. Aucun message ne lui sera envoyé.</p></div>
        <header class="fiche-tete"><div class="cadre fiche-entete illustree">
            <div>
                <p class="etiquette">Exemple · Quartier imaginaire</p>
                <h1>École Les Manguiers</h1>
                <p class="resume">Primaire et collège · Établissement privé</p>
                <p>Un portail vert à côté du marché, en face du terrain de sport.</p>
                <p class="note">Repère relevé sur place le 18 novembre 2026.</p>
            </div>
            <img src="/dessins/demo-facade.svg" alt="" width="360" height="225">
        </div></header>
        <div class="cadre fiche-corps">
            <div class="fiche-contenu">
                <section><h2>Les cours</h2><p>Le matin pour les classes de primaire, l’après-midi pour le collège. Vérifiez les heures de la classe qui vous intéresse.</p></section>
                <section><h2>Les frais</h2><p>Une école peut autoriser la publication de ses tarifs. Vous voyez alors la période, le niveau concerné et la date de son accord.</p></section>
                <section><h2>Avant de vous déplacer</h2><p>Sur une fiche réelle, vous pouvez appeler si un numéro est affiché et écrire à la direction si elle reçoit les messages sur NTanova.</p>
                    <a href="/methode/#m-mentions">Comprendre les mentions datées</a>
                </section>
            </div>
            <aside><section class="panneau"><h2>Et pour votre école ?</h2>
                <p>Vérifiez si votre établissement apparaît déjà dans l’annuaire.</p>
                <a class="bouton" href="/ecoles/">Chercher mon établissement</a><a href="/pour-les-ecoles/">Découvrir l’espace école</a>
            </section></aside>
        </div>
    </article>
</x-public.page>
