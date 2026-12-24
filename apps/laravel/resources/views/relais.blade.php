<x-mise-en-page titre="Espace relais">
    <p>Signalez une école où que vous soyez au Congo-Brazzaville. Ne saisissez aucun nom de personne ni numéro privé.</p>
    <form method="post" action="{{ route('relais.relever') }}">
        @csrf
        <input type="hidden" name="proprietaire" value="{{ auth()->id() }}">
        <input type="hidden" name="id" value="{{ $envoi }}">
        <input type="hidden" name="prisLe" value="{{ now()->toIso8601String() }}">
        <label>Nom affiché sur l’enseigne
            <input name="nomEnseigne" required maxlength="200" value="{{ old('nomEnseigne') }}">
        </label>
        <label>Type d’école
            <select name="typeEcole" required>
                <option value="">Choisir</option>
                @foreach (\App\Models\SchoolReport::TYPES as $cle => $texte)
                    <option value="{{ $cle }}" @selected(old('typeEcole') === $cle)>{{ $texte }}</option>
                @endforeach
            </select>
        </label>
        <label>Ville, quartier et repère
            <input name="repere" required maxlength="500" value="{{ old('repere') }}">
        </label>
        <button>Transmettre le relevé</button>
    </form>
    <h2>Mes relevés</h2>
    @forelse ($fiches as $item)
        <article class="dossier">
            <h3>{{ $item->school_name }}</h3>
            <p>{{ \App\Models\SchoolReport::ETATS[$item->status] }}</p>
            @foreach ($item->dialogue as $message)<p>{{ $message['texte'] }}</p>@endforeach
            @if ($item->status === 'precision')
                <form method="post" action="{{ route('signalements.reagir',$item) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    <label>Votre réponse <textarea name="message" maxlength="500" required></textarea></label>
                    <button name="geste" value="repondre">Répondre</button>
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Vous n’avez transmis aucun relevé.</x-ui.vide>
    @endforelse
    {{ $fiches->links() }}
</x-mise-en-page>
