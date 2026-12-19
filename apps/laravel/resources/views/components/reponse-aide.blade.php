@props(['cas'])
<fieldset>
    <legend>Indiquer la prochaine démarche</legend>
    @foreach ($cas->reponses() as $cle=>$phrase)
        <label><input type="radio" name="reponse" value="{{ $cle }}"> {{ $phrase }}</label>
    @endforeach
</fieldset>
<button name="geste" value="repondre">Répondre dans Mon compte</button>
