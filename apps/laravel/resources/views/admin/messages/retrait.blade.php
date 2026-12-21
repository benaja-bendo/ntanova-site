@use('App\Actions\Messages\Retirer')
<h2>Suivi du retrait</h2>
@if($etape==='verifier')
    <label for="controle">Comment avez-vous vérifié la demande ?</label>
    <select name="controle" id="controle">
        <option value="">Choisir</option>
        @foreach(Retirer::CONTROLES as $cle=>$texte)<option value="{{ $cle }}">{{ $texte }}</option>@endforeach
    </select>
    <label for="precisions">Précision pour une autre vérification</label>
    <input id="precisions" name="precisions" maxlength="160">
    <button name="geste" value="verifier">Confirmer la vérification</button>
    <button name="geste" value="verification_impossible">Vérification impossible</button>
@elseif($etape==='retirer')
    <fieldset><legend>Éléments concernés</legend>
        @foreach(Retirer::CIBLES as $cle=>$texte)
            <label><input type="checkbox" name="cibles[]" value="{{ $cle }}" @checked(in_array($cle,$message->handling['removal']['targets'] ?? []))> {{ $texte }}</label>
        @endforeach
    </fieldset>
    @if(count($photos))
        <label for="photo">Photo concernée</label>
        <select name="photo" id="photo"><option value="">Aucune</option>
            @foreach($photos as $photo)<option value="{{ $photo->id }}" @selected(($message->handling['removal']['target_photo_id'] ?? null)===$photo->id)>{{ $photo->kind }} · {{ $photo->public_code }}</option>@endforeach
        </select>
    @endif
    <button name="geste" value="cibler">Enregistrer les éléments</button>
    @if(isset($message->handling['removal']['targets']))
        <p>Effectuez le retrait sur la fiche avant de vérifier. Enregistrer les éléments ne modifie pas le site.</p>
        @if(in_array('texte',$message->handling['removal']['targets']))<label><input type="checkbox" name="texteRelu" value="1"> J’ai relu le texte après le retrait.</label>@endif
        <button name="geste" value="base">Vérifier le retrait en base</button>
    @endif
@elseif($etape==='publier')
    <label for="execution">Numéro d’exécution, si disponible</label>
    <input id="execution" name="execution" maxlength="20">
    <button name="geste" value="publier">Consigner la demande de publication</button>
@elseif($etape==='constater')
    <p>Vérifiez les deux sites avant de consigner le constat.</p>
    <label for="essai">Vérification sur le site d’essai</label><input type="date" name="essai" id="essai">
    <label for="production">Vérification en production</label><input type="date" name="production" id="production">
    <button name="geste" value="constater">Enregistrer le constat</button>
@endif
