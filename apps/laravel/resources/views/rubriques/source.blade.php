{{-- D'où vient ce que NTanova prépare pour une école qui a un compte. Lu par NTanova seulement. --}}
@if ($ecoleConfirme)
    <label for="source-reference">D’où vient ce renseignement ? Gardé en privé (obligatoire)</label>
    <input id="source-reference" type="text" name="source_reference" minlength="3" maxlength="400" required value="{{ $saisi('source_reference') }}" placeholder="Appel de la directrice le 20 décembre">
    <x-erreur champ="source_reference" viser/>
@endif
