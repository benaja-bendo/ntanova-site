@props(['envoi', 'interne'=>false])
<form method="post" class="dossier" action="{{ route($interne ? 'admin.signalements.creer' : 'signalements.envoyer') }}">
    @csrf
    <input type="hidden" name="envoi" value="{{ old('envoi', $envoi) }}">
    @unless ($interne)
        <label for="source">Votre démarche</label>
        <select id="source" name="source">
            <option value="particulier">Je signale une école absente</option>
            <option value="direction" @selected(old('source') === 'direction')>Je déclare mon établissement</option>
        </select>
    @endunless
    <label for="nom">Nom de l’établissement</label>
    <input id="nom" name="nom" value="{{ old('nom') }}" required maxlength="200">
    <label for="ville">Ville ou localité</label>
    <input id="ville" name="ville" value="{{ old('ville') }}" required maxlength="120">
    <label for="quartier">Quartier ou village, si connu</label>
    <input id="quartier" name="quartier" value="{{ old('quartier') }}" maxlength="120">
    <label for="type">Type d’établissement</label>
    <select id="type" name="type">
        @foreach (\App\Models\SchoolReport::TYPES as $cle => $libelle)
            <option value="{{ $cle }}" @selected(old('type','non_indique') === $cle)>{{ $libelle }}</option>
        @endforeach
    </select>
    <label for="precision">Comment reconnaître ce site ?</label>
    <p class="indication">Indiquez un repère, sans nom ni numéro personnel.</p>
    <textarea id="precision" name="precision" maxlength="500">{{ old('precision') }}</textarea>
    <button>{{ $interne ? 'Comparer aux écoles connues' : 'Envoyer le signalement' }}</button>
</form>
