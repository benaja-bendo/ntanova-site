@use('App\Support\Enseignement')
<x-public.page vitrine titre="Exemple de fiche d’école" description="Découvrez comment préparer une visite à partir d’une fiche fictive." :indexable="false" :assets="['resources/css/fiche.css']">
    <article class="fiche">
        <div class="cadre"><p class="alerte"><strong>Fiche de démonstration.</strong> Cette école est inventée. Aucun message ne lui sera envoyé.</p></div>
        <header class="fiche-tete"><div class="cadre fiche-entete illustree">
            <div>
                <p class="etiquette">Exemple · {{ $exemple['lieu'] }}</p>
                <h1>{{ $exemple['nom'] }}</h1>
                <p class="resume">{{ $exemple['niveaux'] }} · {{ $exemple['statut'] }}</p>
                <p>{{ $exemple['repere'] }}</p>
                <p class="note">Repère relevé sur place le {{ Enseignement::date($exemple['releve']) }}.</p>
            </div>
            <img src="/dessins/demo-facade.svg" alt="" width="360" height="225">
        </div></header>
        <div class="cadre fiche-corps">
            <div class="fiche-contenu">
                <section><h2>Horaires</h2>
                    @foreach($exemple['horaires'] as $horaire)
                        <p><strong>{{ $horaire['classes'] }}</strong><br>{{ $horaire['heures'] }}</p>
                    @endforeach
                </section>
                <section><h2>Les frais</h2>
                    @include('fiche.grille', ['grille' => $exemple['frais']])
                    <p>Sur une fiche réelle, les tarifs ne paraissent qu’avec l’accord daté de la direction. Une ligne qui manque ne veut pas dire «&nbsp;gratuit&nbsp;»&nbsp;: demandez à l’école.</p>
                </section>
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
