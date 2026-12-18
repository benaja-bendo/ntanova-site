<x-layouts.espace titre="Mes appareils de vérification">
    <h1>Mes appareils de vérification</h1>
    @if ($errors->any())
        <p class="espace-erreur" role="alert">{{ $errors->first() }}</p>
    @endif
    <p>Après activation, vous devrez saisir un code à chaque connexion, y compris avec Google. Vous pouvez enregistrer jusqu’à trois appareils.</p>
    <p>Faites vos changements dans les cinq minutes qui suivent votre connexion. Chaque modification ferme toutes vos sessions.</p>
    @if ($personne->aUnSecondFacteur())
        <h2>Appareils enregistrés</h2>
        <ul>
            @foreach ($personne->secondsFacteurs as $nom)
                <li>{{ $nom }}</li>
            @endforeach
        </ul>
        <p>Pour remplacer un appareil perdu, connectez-vous avec celui que vous gardez. L’administration doit conserver au moins deux appareils.</p>
    @endif
    @if (!$personne->preuveRecente)
        <p>Pour modifier vos appareils, reconnectez-vous.</p>
        <form method="post" action="{{ route('deconnexion') }}" class="espace-formulaire">
            @csrf
            <button type="submit">Me déconnecter</button>
        </form>
    @elseif ($personne->minimumAppareils === 2 && !$personne->aUnSecondFacteur())
        <p>Contactez NTanova pour rétablir vos appareils après vérification de votre identité.</p>
    @else
        <h2>Ajouter ou remplacer un appareil</h2>
        <form method="post" action="{{ route('appareils.create') }}" class="espace-formulaire">
            @csrf
            @if ($autres)
                <label for="ancien">Que souhaitez-vous faire ?</label>
                <select id="ancien" name="ancien">
                    @if (count($personne->secondsFacteurs) < 3)
                        <option value="">Ajouter un appareil</option>
                    @endif
                    @foreach ($autres as $id => $nom)
                        <option value="{{ $id }}">Remplacer {{ $nom }}</option>
                    @endforeach
                </select>
            @endif
            <label for="nom">Nom du nouvel appareil</label>
            <input name="nom" id="nom" required maxlength="50" placeholder="Téléphone de secours">
            <button type="submit">Configurer l’appareil</button>
        </form>
        @if (count($personne->secondsFacteurs) > $personne->minimumAppareils)
            <details>
                <summary>Retirer un appareil</summary>
                <form method="post" action="{{ route('appareils.destroy') }}" class="espace-formulaire">
                    @csrf
                    @method('DELETE')
                    <label for="retrait">Appareil à retirer</label>
                    <select id="retrait" name="ancien" required>
                        <option value="">Choisir un appareil</option>
                        @foreach ($autres as $id => $nom)
                            <option value="{{ $id }}">{{ $nom }}</option>
                        @endforeach
                    </select>
                    <button type="submit">Confirmer le retrait</button>
                </form>
            </details>
        @endif
    @endif
    <p><a href="{{ route('compte') }}">Retour à mon compte</a></p>
</x-layouts.espace>
