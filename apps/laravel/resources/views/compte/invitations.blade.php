<x-layouts.espace titre="Invitations reçues">
    <x-slot:entete>
        <form method="post" action="{{ route('deconnexion') }}">
            @csrf
            <button type="submit" class="espace-lien">Se déconnecter</button>
        </form>
    </x-slot:entete>

    <h1>Invitations reçues</h1>
    @if ($errors->any())
        <p class="espace-erreur" role="alert">{{ $errors->first() }}</p>
    @endif

    @if ($invitations === [])
        <p>Aucune invitation en attente.</p>
        <p class="espace-note">Une invitation est nominative : elle est liée à votre adresse de connexion, après vérification de votre désignation auprès de l’établissement.</p>
    @else
        <p>NTanova a vérifié votre désignation auprès de l’établissement. Vérifiez ce qui sera ouvert, puis acceptez ou refusez. Vous pouvez aussi y revenir plus tard, avant la date limite.</p>
        <ul class="espace-invitations">
            @foreach ($invitations as $invitation)
                <li class="espace-invitation" aria-labelledby="invitation-{{ $invitation->id }}">
                    <h2 id="invitation-{{ $invitation->id }}">{{ $invitation->ecole }}</h2>
                    <dl class="espace-fiche">
                        <dt>Site</dt>
                        <dd>{{ $invitation->site ?? 'Tout l’établissement' }}</dd>
                        <dt>Rôle</dt>
                        <dd>{{ $invitation->libelleDuRole() }}</dd>
                        @if ($invitation->numeroPublic)
                            <dt>Numéro public du site</dt>
                            <dd>Vous pourrez proposer de l’ajouter, de le modifier ou de le retirer.</dd>
                        @endif
                        <dt>À accepter avant le</dt>
                        <dd>{{ $invitation->echeance->court() }}</dd>
                    </dl>
                    <form method="post" action="{{ route('invitations.store') }}" class="espace-formulaire">
                        @csrf
                        <input type="hidden" name="invitation" value="{{ $invitation->id }}">
                        <button type="submit" name="decision" value="accepter">Accepter</button>
                    </form>
                    <details>
                        <summary>Refuser</summary>
                        <p>NTanova sera informée de votre refus. Aucune explication n’est demandée. Pour changer d’avis, il faudra demander une nouvelle invitation à NTanova.</p>
                        <form method="post" action="{{ route('invitations.store') }}" class="espace-formulaire">
                            @csrf
                            <input type="hidden" name="invitation" value="{{ $invitation->id }}">
                            <button type="submit" name="decision" value="refuser" class="espace-refus">Oui, refuser</button>
                        </form>
                    </details>
                </li>
            @endforeach
        </ul>
    @endif
    <p><a href="{{ route('compte.acces') }}">Mes accès</a></p>
    <p><a href="{{ route('compte') }}">Retour à mon compte</a></p>
</x-layouts.espace>
