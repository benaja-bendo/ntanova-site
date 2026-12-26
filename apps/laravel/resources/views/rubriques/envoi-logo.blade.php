@use('App\Actions\Rubriques\ContenuRubrique')
{{-- Un fichier, une case, un bouton : un logo n'a ni légende ni sujet. --}}
@php(['format' => $format, 'poids' => $poids] = ContenuRubrique::refusPhoto())
<p><a class="lien-compte" href="{{ $retour }}">Revenir aux photos</a></p>
@if ($autresSites->isNotEmpty())<p>Ce logo paraîtra sur la page de chaque lieu de l’école.</p>@endif
<form method="post" enctype="multipart/form-data" action="{{ $action }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
    @csrf
    <input type="hidden" name="kind" value="logo">
    <label for="logo-fichier">Votre logo : une image JPEG, PNG ou WebP, {{ ContenuRubrique::photoMo() }} Mo au plus</label>
    <input id="logo-fichier" type="file" name="fichier" accept="{{ implode(',', ContenuRubrique::FORMATS_PHOTO) }}" required
        aria-describedby="logo-refus" data-format="{{ $format }}" data-poids="{{ $poids }}" data-octets="{{ ContenuRubrique::photoMo() * 1024 ** 2 }}">
    <p class="erreur" id="logo-refus" role="alert" @if ($errors->has('fichier')) tabindex="-1" autofocus @else hidden @endif>{{ $errors->first('fichier') }}</p>
    <x-erreur champ="kind" viser/>
    <figure class="apercu-logo" data-apercu-fichier hidden><img alt="Le logo choisi"><figcaption class="indication">Voici le logo que vous allez envoyer.</figcaption></figure>
    <label><input type="checkbox" name="controle_personnes" value="1" required> C’est bien le logo de l’école, et j’ai le droit de le publier. Aucune personne n’y est reconnaissable (obligatoire).</label>
    <x-erreur champ="controle_personnes" viser/>
    <button type="submit">Envoyer ce logo</button>
    <p class="indication">NTanova le vérifiera. Votre page ne change pas avant.</p>
</form>
@vite('resources/js/photo.js')
