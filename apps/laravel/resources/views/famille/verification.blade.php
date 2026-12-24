<p>Inscription du {{ $inscription->starts_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }} au {{ $inscription->ends_at->copy()->timezone('Africa/Brazzaville')->subDay()->isoFormat('Do MMMM YYYY') }} inclus.</p>
<x-controle-inscription/>
<x-ui.confirmation name="representation" value="on">J’ai vérifié que cette personne peut représenter cet enfant pour cette année.</x-ui.confirmation>
<fieldset>
    <legend>Informations autorisées</legend>
    @foreach (\App\Models\FamilyAuthorization::disponibles() as $cle=>$titre)
        @if ($cle!=='documents' || $inscription->documents->isNotEmpty())
            <label><input type="checkbox" name="droits[]" value="{{ $cle }}"> {{ $titre }}</label>
        @endif
    @endforeach
</fieldset>
@if ($inscription->documents->isNotEmpty())
    <fieldset>
        <legend>Si vous autorisez des documents, choisissez lesquels</legend>
        @foreach ($inscription->documents as $doc)
            <label><input type="checkbox" name="documents[]" value="{{ $doc->id }}"> {{ $doc->title }} · réf. {{ substr($doc->id,-8) }}</label>
        @endforeach
    </fieldset>
@endif
<label>Premier jour d’accès <input name="debut" type="date" required></label>
<label>Premier jour sans accès <input name="fin" type="date" required></label>
<p>À la date de réexamen, l’accès s’arrête jusqu’à une nouvelle vérification. Pour simuler la majorité, indiquez une date fictive. Aucune date de naissance n’est nécessaire.</p>
<label>Réexamen obligatoire le <input name="reexamen" type="date" required></label>
