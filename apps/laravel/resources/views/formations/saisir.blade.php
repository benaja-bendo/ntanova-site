@use('App\Models\CampusPublicationProposal')
@php
    $initial = request()->isMethod('get');
    $origine = $initial && $demande ? 'declaration_ecole' : ($saisie['source_origin'] ?? '');
    $reference = $initial && $demande ? 'Réponse de l’école à ma question' : ($saisie['source_reference'] ?? '');
@endphp
<form method="post" action="{{ $action }}" autocomplete="off">
    @csrf
    <input type="hidden" name="preuve" value="{{ $preuve }}">
    @if (in_array($operation, ['creer', 'corriger'], true))
        @include('formations.champs-formation')
    @elseif (in_array($operation, ['ajouter_groupe', 'modifier_groupe'], true))
        @include('formations.champs-groupe')
    @else
        <x-ui.message>{{ $operation === 'retirer' ? 'La formation, ses groupes et ses tarifs disparaîtront de la page.' : 'Ce groupe ne sera plus proposé. La formation restera visible.' }}</x-ui.message>
        <label for="motif">Pourquoi ce retrait ? Gardé en privé (obligatoire)</label>
        <textarea id="motif" name="motif" rows="2" required maxlength="400">{{ $saisie['motif'] ?? '' }}</textarea>
        <x-erreur champ="motif" viser/>
    @endif
    <h2>D’où vient ce renseignement&nbsp;?</h2>
    <div class="champs-paires">
        <div>
            <label for="source_origin">Origine (obligatoire)</label>
            <select id="source_origin" name="source_origin" required>
                <option value="">Choisir l’origine</option>
                @foreach (CampusPublicationProposal::ORIGINES as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($origine === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="source_origin" viser/>
        </div>
        <div>
            <label for="date">Date du renseignement (obligatoire)</label>
            <input id="date" name="date" type="date" max="{{ $jour }}" value="{{ $demande->evidence['recu'] ?? $saisie['date'] ?? '' }}" required @readonly($demande)>
            <x-erreur champ="date" viser/>
        </div>
    </div>
    <label for="source_reference">Référence, gardée en privé (obligatoire)</label>
    <input id="source_reference" name="source_reference" required minlength="3" maxlength="400" value="{{ $reference }}" placeholder="Appel avec le responsable">
    <x-erreur champ="source_reference" viser/>
    <p class="indication">La page publique dira l’origine et la date, jamais cette référence.</p>
    @unless (in_array($operation, ['retirer', 'retirer_groupe'], true))
        <details @if ($errors->has('revoir') || filled($saisie['revoir'] ?? null)) open @endif>
            <summary>Prévoir une prochaine vérification (facultatif)</summary>
            <label for="revoir">Revoir ce renseignement le</label>
            <input id="revoir" name="revoir" type="date" value="{{ $saisie['revoir'] ?? '' }}">
            <x-erreur champ="revoir" viser/>
        </details>
    @endunless
    <button name="geste" value="apercu">Voir l’aperçu</button>
</form>
