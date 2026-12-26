@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
{{-- Choisir, ranger, voir le résultat, puis envoyer. Affiché par photos-ecole.js ; sans script, le formulaire d'une photo reste. --}}
@php
    ['format' => $format, 'poids' => $poids] = ContenuRubrique::refusPhoto();
    // Combien de photos cette personne a déjà envoyées : après un rechargement, le compte dit ce qui est vraiment parti.
    $parties = CampusSectionProposal::query()->where('campus_id', $site->id)->where('section', 'photos')->where('operation', 'enregistrer')->where('author_id', auth()->id())->count();
    $enGalerie = $site->media->where('kind', 'gallery')->count();
@endphp
<form class="envoi-photos" method="post" action="{{ $action }}" hidden data-envoi-photos data-parties="{{ $parties }}" data-retour="{{ $retour }}" data-format="{{ $format }}" data-poids="{{ $poids }}"
    data-octets="{{ ContenuRubrique::photoMo() * 1024 ** 2 }}" data-places="{{ max(0, ContenuRubrique::GALERIE_MAX - $enGalerie) }}" data-pleine="Une page montre {{ ContenuRubrique::GALERIE_MAX }} photos au plus, et sa couverture.">
    @csrf
    <p>Choisissez une ou plusieurs photos : JPEG, PNG ou WebP, {{ ContenuRubrique::photoMo() }} Mo au plus chacune. Vous verrez le résultat avant d’envoyer.</p>
    <input type="file" multiple hidden data-fichiers accept="{{ implode(',', ContenuRubrique::FORMATS_PHOTO) }}">
    <div class="boutons-photos">
        <button type="button" class="secondaire" data-ajouter>Choisir des photos</button>
        @if ($peutCommun)<x-ui.bouton href="{{ $retour }}?envoi=logo#formulaire-rubrique" second>Envoyer un logo</x-ui.bouton>@endif
    </div>
    <p role="status" data-etat></p>
    <ol class="cartes-photos" data-cartes></ol>
    <template data-modele>
        <li>
            <img alt="">
            <div>
                <strong data-nom></strong>
                <button type="button" class="secondaire" data-couvrir></button>
            </div>
            <p class="erreur" role="alert" data-refus hidden></p>
            <div class="boutons-photos">
                <button type="button" class="secondaire" data-avant>Avancer</button>
                <button type="button" class="secondaire" data-apres>Reculer</button>
                <button type="button" class="secondaire" data-enlever>Enlever</button>
            </div>
            <details>
                <summary>Ajouter une légende (facultatif)</summary>
                <label data-pour="caption">Légende, lue sous la photo</label>
                <input name="caption" maxlength="160">
                <label data-pour="subject">Ce que l’on voit</label>
                <select name="subject">
                    <option value="">Choisir</option>
                    @foreach (ContenuRubrique::SUJETS_MEDIA as $cle => $libelle)<option value="{{ $cle }}">{{ $libelle }}</option>@endforeach
                </select>
                <label data-pour="alt_text">Description pour une personne qui ne voit pas la photo</label>
                <input name="alt_text" maxlength="160">
                <label data-pour="source">D’où vient la photo, gardé en privé</label>
                <input name="source" maxlength="200">
            </details>
        </li>
    </template>
    <div data-suite hidden>
        <section data-apercu aria-labelledby="titre-apercu-photos">
            <h3 id="titre-apercu-photos">Ce que les familles verront</h3>
            <p data-sans-couverture>{{ $site->media->firstWhere('kind', 'cover') ? 'La couverture ne change pas.' : 'Aucune couverture choisie.' }} Pour en choisir une, touchez « Mettre en couverture ».</p>
            <div data-couverture hidden>
                <p>{{ $site->media->firstWhere('kind', 'cover') ? 'Cette photo remplacera la couverture actuelle.' : 'En haut de votre page, et dans la liste des écoles.' }}</p>
                <div class="apercu-cadrage">
                    <figure class="cadrage-telephone"><div data-image></div><figcaption class="indication">En haut de la page, entière</figcaption></figure>
                    <figure class="cadrage-liste"><div data-image></div><figcaption class="indication">Dans la liste, recadrée au centre</figcaption></figure>
                </div>
            </div>
            <div data-galerie hidden>
                <p>{{ $enGalerie ? 'Dans « En images », dans cet ordre, après '.($enGalerie > 1 ? 'les '.$enGalerie.' photos déjà en ligne.' : 'la photo déjà en ligne.') : 'Dans « En images », dans cet ordre.' }}</p>
                <div class="galerie-apercu" data-image></div>
            </div>
        </section>
        <label class="confirmation"><input type="checkbox" required data-controle> <span>Aucun enfant, aucune personne n’est reconnaissable sur ces photos, et j’ai le droit de les publier (obligatoire).</span></label>
        <button data-envoyer></button>
        <p class="indication">NTanova les vérifiera. Votre page ne change pas avant.</p>
    </div>
</form>
@vite('resources/js/photos-ecole.js')
