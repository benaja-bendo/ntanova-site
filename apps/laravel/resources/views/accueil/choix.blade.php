<section class="cadre depart">
    <div class="actions">
        <h2>Par où commencer ?</h2>
        <button type="button" aria-controls="idee" aria-expanded="false" class="lien-icone" hidden><x-public.icone nom="de"/>Idée au hasard</button>
    </div>
    <div id="idee" class="actions" hidden>
        <div aria-live="polite"><span>Vous aimez…</span><strong></strong></div>
        <a class="bouton" href="/orienter/#o-domaines">Explorer les domaines</a>
        <button type="button">Autre idée</button>
        <button type="button" aria-label="Fermer la piste"><x-public.icone nom="fermer"/></button>
    </div>
    <div class="pistes">
        @foreach([
            ['voie', 'Trouver ma voie', 'À partir de mes goûts', '/orienter/#o-activites'],
            ['enfant', 'Pour un enfant', 'De la maternelle au lycée', '/ecoles/?niveau=M,P,C,L'],
            ['bac', 'Après le bac', 'BTS, licence, master', '/ecoles/?diplome=bts,licence,master'],
            ['metiers', 'Me former', 'Langues et métiers', '/orienter/#o-domaines'],
        ] as [$dessin, $titre, $detail, $lien])
            <a href="{{ $lien }}">
                <img src="/build/assets/{{ $dessin }}.svg" alt="" width="62" height="60">
                <x-public.icone nom="chevron"/>
                <strong>{{ $titre }}</strong>
                <small>{{ $detail }}</small>
            </a>
        @endforeach
    </div>
</section>
