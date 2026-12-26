@use('App\Support\Demandes\Place')
@use('App\Actions\Rubriques\ComparerRubrique')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusPublicationProposal')
<form id="preparer" method="post" action="{{ Place::garder(route('admin.catalogue.publier.preparer', $site)) }}">
    @csrf
    <label for="pub-origin">Origine de l’information</label>
    <select id="pub-origin" name="source_origin" required>
        @foreach (CampusPublicationProposal::ORIGINES as $cle => $libelle)
            <option value="{{ $cle }}" @selected(old('source_origin', $ecrit['source_origin'] ?? null ?: ($site->origin === 'relais' ? 'relais' : 'fondateur')) === $cle)>{{ $libelle }}</option>
        @endforeach
    </select>
    <x-erreur champ="source_origin" viser/>

    <label for="pub-source">Source communicable (ex. relevé accepté, recherche documentée)</label>
    <input id="pub-source" type="text" name="source_label" maxlength="200" required value="{{ old('source_label', $ecrit['source_label'] ?? $releve['source'] ?? '') }}">
    <x-erreur champ="source_label" viser/>

    <label for="pub-ref">Référence détaillée (privée, jamais publiée)</label>
    <input id="pub-ref" type="text" name="source_reference" maxlength="500" value="{{ old('source_reference', $ecrit['source_reference'] ?? $releve['reference'] ?? '') }}">
    <x-erreur champ="source_reference" viser/>

    <label for="pub-date">Date d’observation ou de publication de la source (laisser vide si inconnue)</label>
    <input id="pub-date" type="date" name="source_date" max="{{ now('Africa/Brazzaville')->toDateString() }}" value="{{ old('source_date', $ecrit['source_date'] ?? $releve['jour'] ?? '') }}">
    <x-erreur champ="source_date" viser/>

    <label for="pub-scope">Ce que tu as vérifié</label>
    <input id="pub-scope" type="text" name="scope_note" maxlength="300" required value="{{ old('scope_note', $ecrit['scope_note'] ?? 'Page publique du site uniquement, sans contact ni tarif non autorisé') }}">
    <x-erreur champ="scope_note" viser/>

    <label for="pub-reason">Pourquoi publier cette page (gardé en privé)</label>
    <textarea id="pub-reason" name="reason" rows="2" maxlength="500" required>{{ old('reason', $ecrit['reason'] ?? null ?: ($releve ? 'Première publication d’une école vue sur place par un relais.' : '')) }}</textarea>
    <x-erreur champ="reason" viser/>

    @if ($diagnostic['propositions_admissibles']->isNotEmpty())
        @php
            $selectionSoumise = old('propositions_soumises') !== null;
            $anciennesPropositions = is_array(old('propositions')) ? old('propositions') : [];
        @endphp
        <input type="hidden" name="propositions_soumises" value="1">
        <fieldset>
            <legend>Rubriques préparées à inclure</legend>
            @foreach ($diagnostic['propositions_admissibles'] as $prop)
                <label>
                    <input type="checkbox" name="propositions[]" value="{{ $prop->id }}" @checked($selectionSoumise ? in_array($prop->id, $anciennesPropositions, true) : true)>
                    {{ ContenuRubrique::resume($prop) }}
                </label>
                <x-comparaison :comparaison="app(ComparerRubrique::class)->handle($prop, $site)"/>
            @endforeach
        </fieldset>
        <x-erreur champ="propositions" viser/>
    @endif

    <button type="submit" @disabled(! $diagnostic['minimum_ok'])>Préparer la publication</button>
</form>
