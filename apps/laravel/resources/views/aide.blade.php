<x-mise-en-page titre="Aide à l’accès">
    @if ($verifie)
        <p>Pour rendre un seul rôle ou quitter une école, consultez <a href="{{ route('acces.index') }}">Mes accès et mes départs</a>.</p>
        <details>
            <summary>Avant de demander la fermeture du compte</summary>
            @foreach ($impacts as $info)<p>{{ $info }}</p>@endforeach
            <p><a class="lien-compte" href="{{ route('mon-compte.fermer') }}">Fermer mon compte moi-même</a></p>
        </details>
        <p>Si vous avez perdu un téléphone, utilisez votre appareil de secours puis renouvelez vos moyens de connexion depuis Mon compte.</p>
    @else
        <p>Confirmez votre adresse avant de demander une aide liée à une école.</p>
    @endif
    <h2 id="demander">Signaler une difficulté</h2>
    <form method="post" action="{{ route('aide.ouvrir') }}">
        @csrf
        <label>Votre demande
            <select name="motif" required>
                <option value="">Choisir</option>
                @foreach (\App\Models\AccessCase::MOTIFS as $cle => $titre)
                    @if ($verifie || $cle === 'compte')
                        <option value="{{ $cle }}" @selected(old('motif', $motif) === $cle)>{{ $titre }}</option>
                    @endif
                @endforeach
            </select>
        </label>
        @if ($verifie)
            <fieldset>
                <legend>Pour un accès ou un départ d’école uniquement</legend>
                <label>Accès concerné
                    <select name="mandat">
                        <option value="">Aucun accès choisi</option>
                        @foreach ($mandats as $mandat)
                            <option value="{{ $mandat->id }}">{{ $mandat->institution->name }} · {{ $mandat->campus?->nomEtVille($mandats->pluck('campus')) ?? 'Tous les sites' }} · {{ $mandat->libelle() }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Ou invitation concernée
                    <select name="invitation">
                        <option value="">Aucune invitation sélectionnée</option>
                        @foreach ($invitations as $invitation)
                            <option value="{{ $invitation->id }}">{{ $invitation->institution->name }} · {{ $invitation->campus?->nomEtVille($invitations->pluck('campus')) ?? 'Tous les sites' }} · {{ $invitation->effectiveStatus()->libelle() }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Numéro de la page du site que vous cherchez
                    <input type="text" name="numero" inputmode="numeric" pattern="[1-9][0-9]{5}" maxlength="6" value="{{ old('numero') }}">
                </label>
            </fieldset>
        @endif
        <x-ui.confirmation name="accord" value="on">J’accepte que NTanova examine l’état de cet accès et transmette ma difficulté au responsable concerné si nécessaire.</x-ui.confirmation>
        <p>Cette demande ne retire aucun accès. Aucune pièce d’identité ni aucun document scolaire n’est nécessaire.</p>
        <button>Demander de l’aide</button>
    </form>
    <h2>Mes demandes</h2>
    @forelse ($demandes as $cas)
        <article class="dossier">
            <h3>{{ \App\Models\AccessCase::MOTIFS[$cas->topic] }}</h3>
            @if ($cas->campus && $verifie)<p>{{ $cas->campus->institution?->name ?? 'École indisponible' }} · {{ $cas->campus->displayName() }}</p>@endif
            <p>{{ \App\Models\AccessCase::ETATS[$cas->status] }} · {{ \App\Models\AccessCase::FILES[$cas->queue] }}</p>
            @if ($cas->answer)<p>{{ \App\Models\AccessCase::REPONSES[$cas->answer] }}</p>@endif
            @if (in_array($cas->status,\App\Models\AccessCase::OUVERTES,true))
                <form method="post" action="{{ route('aide.retirer',$cas) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $cas->revision }}">
                    <button class="secondaire">Retirer ma demande</button>
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucune demande pour le moment.</x-ui.vide>
    @endforelse
    {{ $demandes->links() }}
</x-mise-en-page>
