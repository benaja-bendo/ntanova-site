{{-- Sans JavaScript, chaque photo s'ouvre par son lien. Avec, elle s'ouvre ici, et le grand format ne part qu'à ce moment. --}}
<dialog class="visionneuse" aria-label="Photos de l’établissement">
    <form method="dialog"><p>{{ $nom }}</p><button aria-label="Fermer"><x-public.icone nom="fermer"/></button></form>
    <figure>
        <div class="scene"><img alt=""><p role="status" hidden>Cette photo n’est plus disponible.</p></div>
        <figcaption><span data-legende></span><span data-rang></span></figcaption>
    </figure>
    <div class="pages" hidden>
        <button type="button" data-pas="-1" aria-label="Photo précédente"><x-public.icone nom="retour"/></button>
        <div data-vignettes></div>
        <button type="button" data-pas="1" aria-label="Photo suivante"><x-public.icone nom="fleche"/></button>
    </div>
</dialog>
