<x-mise-en-page titre="Écrire à la direction">
    <p class="contexte"><strong>{{ \App\Models\SchoolEnquiry::destination($site) }}</strong></p>
    <p>NTanova ne joint ni votre nom ni vos coordonnées. Si la direction répond, vous retrouverez sa réponse dans <a href="{{ route('dialogue.index') }}">vos messages</a>.</p>

    <form method="post" action="{{ route('dialogue.envoyer', $site->public_number) }}" class="dossier" autocomplete="off">
        @csrf
        <input type="hidden" name="envoi" value="{{ $envoi }}">
        <label for="sujet">Sujet</label>
        <select id="sujet" name="sujet" @if(isset($erreurs) && $erreurs->has('sujet')) aria-invalid="true" aria-describedby="erreur-sujet" @endif>
            @foreach (\App\Models\SchoolEnquiry::SUJETS as $cle => $libelle)
                <option value="{{ $cle }}" @selected(($sujet ?? 'autre') === $cle)>{{ $libelle }}</option>
            @endforeach
        </select>
        @if (isset($erreurs) && $erreurs->has('sujet'))
            <p id="erreur-sujet" class="erreur" role="alert">{{ $erreurs->first('sujet') }}</p>
        @endif

        <label for="question">Votre question</label>
        <p id="aide-question" class="indication">800 caractères maximum. Évitez les noms, coordonnées et détails personnels, surtout ceux d’enfants.</p>
        <textarea id="question" name="question" rows="5" required maxlength="800" aria-describedby="aide-question erreur-question"
            @if(isset($erreurs) && $erreurs->has('question')) aria-invalid="true" @endif>{{ $question ?? '' }}</textarea>
        <div id="erreur-question">
            @if (isset($erreurs) && $erreurs->has('question'))
                <p class="erreur" role="alert">{{ $erreurs->first('question') }}</p>
            @endif
        </div>

        <label><input type="checkbox" name="accord" value="1" required
            @if(isset($erreurs) && $erreurs->has('accord')) aria-invalid="true" aria-describedby="erreur-accord" @endif>
            J’accepte de transmettre ma question à la direction de ce site.
        </label>
        @if (isset($erreurs) && $erreurs->has('accord'))
            <p id="erreur-accord" class="erreur" role="alert">{{ $erreurs->first('accord') }}</p>
        @endif
        <button type="submit">Envoyer à la direction</button>
    </form>
    <a class="lien-compte" href="{{ $site->adressePublique() }}/">Revenir à la page de l’établissement</a>
</x-mise-en-page>
