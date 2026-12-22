<x-mise-en-page titre="Poser une question à l’école">
    <nav class="fil-ariane" aria-label="Fil d’Ariane">
        <a href="{{ route('mon-compte') }}">Mon compte</a>
        <span aria-hidden="true">›</span>
        <a href="{{ route('dialogue.index') }}">Mes messages aux écoles</a>
        <span aria-hidden="true">›</span>
        <span aria-current="page">Nouvelle question</span>
    </nav>
    <p class="contexte"><strong>{{ \App\Models\SchoolEnquiry::destination($site) }}</strong></p>
    @if (! empty($contexteSelection['label']))
        <p class="contexte">
            @if ($contexteSelection['kind'] === 'groupe')
                À propos du groupe :
            @elseif ($contexteSelection['kind'] === 'classe')
                À propos de la classe ou du cycle :
            @else
                À propos de la formation :
            @endif
            <strong>{{ $contexteSelection['label'] }}</strong>
            @if (! empty($contexteSelection['detail']))
                <br><span class="indication">{{ $contexteSelection['detail'] }}</span>
            @endif
        </p>
    @elseif (! empty($programme))
        <p class="contexte">À propos de la formation : <strong>{{ $programme->title }}</strong></p>
    @endif
    <p>NTanova ne joint ni votre nom ni vos coordonnées. Aucun délai de réponse n’est garanti : si l’établissement répond, vous serez prévenu par courriel (sans contenu sensible) et retrouverez sa réponse dans <a href="{{ route('dialogue.index') }}">vos messages</a>.</p>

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
            J’accepte de transmettre ma question à l’établissement concerné.
        </label>
        @if (isset($erreurs) && $erreurs->has('accord'))
            <p id="erreur-accord" class="erreur" role="alert">{{ $erreurs->first('accord') }}</p>
        @endif
        <button type="submit">Envoyer la question</button>
    </form>
    <a class="lien-compte" href="{{ $site->adressePublique() }}/">Revenir à la page de l’établissement</a>
</x-mise-en-page>
