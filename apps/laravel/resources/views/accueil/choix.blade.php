<section class="cadre depart">
    <div class="actions">
        <h2>Par où commencer ?</h2>
        <button type="button" aria-controls="idee" aria-expanded="false" class="lien-icone" hidden><x-public.icone nom="de"/>Idée au hasard</button>
    </div>
    <div id="idee" class="actions" data-idees="{{ json_encode($idees) }}" hidden>
        <div aria-live="polite"><span>Vous aimez…</span><strong></strong></div>
        <a class="bouton" href="/orienter/#o-domaines"><span>Explorer les domaines</span><x-public.icone nom="fleche"/></a>
        <button type="button" data-idee="autre"><x-public.icone nom="relancer"/>Autre idée</button>
        <button type="button" data-idee="fermer" aria-label="Fermer la piste"><x-public.icone nom="fermer"/></button>
    </div>
    <x-public.pistes :pistes="[
        ['voie', 'Trouver ma voie', 'À partir de mes goûts', '/orienter/#o-activites'],
        ['enfant', 'Pour un enfant', 'De la maternelle au lycée', '/orienter/pour-un-enfant/'],
        ['bac', 'Après le bac', 'BTS, licence, master', '/orienter/apres-le-bac/'],
        ['metiers', 'Me former', 'Langues et métiers', '/orienter/me-former/'],
    ]"/>
</section>
