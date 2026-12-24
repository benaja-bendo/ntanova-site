@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$direction" titre="Mon équipe">
    <x-contexte :mandat="$direction"/>
    <nav><a href="{{ AdressesEcole::espace($direction) }}">Espace de direction</a><a href="{{ AdressesEcole::fonctions($direction) }}">Adapter les fonctions</a></nav>
    <h2>Inviter une personne</h2>
    <p>L’invitation expire après {{ \App\Models\SchoolInvitation::VALIDITE_EN_JOURS }} jours. La mission peut commencer plus tard.</p>
    @forelse ($fonctions as $fonction)
        <details class="dossier">
            <summary>{{ $fonction->name }} · {{ $fonction->campus?->displayName($sites) ?? 'Tous les sites' }}</summary>
            @forelse ($fonction->permissions as $permission)
                <p>{{ $fonction::DROITS[$permission] }}</p>
            @empty
                <x-ui.vide>Cette fonction ne donne encore aucun droit.</x-ui.vide>
            @endforelse
            <form method="post" action="{{ AdressesEcole::equipeInviter($direction) }}">
                @csrf
                <input type="hidden" name="fonction" value="{{ $fonction->id }}">
                <input type="hidden" name="version" value="{{ $fonction->revision }}">
                <label>Site de la mission
                    <select name="site" required>
                        @foreach ($sites as $site)
                            @if (!$fonction->campus_id || $site->id === $fonction->campus_id)
                                <option value="{{ $site->id }}">{{ $site->nomEtVille($sites) }}</option>
                            @endif
                        @endforeach
                    </select>
                </label>
                <label>Adresse de la personne <input type="email" name="email" maxlength="254" required></label>
                <p>Heure de Brazzaville. Sans dates, l’accès commence à l’acceptation et dure jusqu’au retrait.</p>
                <label>Début <input name="debut" type="datetime-local"></label>
                <label>Fin <input name="fin" type="datetime-local"></label>
                <button>Envoyer l’invitation</button>
            </form>
        </details>
    @empty
        <x-ui.vide>Créez une fonction avant d’inviter votre équipe.</x-ui.vide>
    @endforelse
    @if ($invitations->count())
        <h2>Invitations en attente</h2>
        @foreach ($invitations as $invitation)
            <p>{{ $invitation->email }} · {{ $invitation->libelle() }} · {{ $invitation->campus->displayName($sites) }}</p>
        @endforeach
        <p><a href="{{ AdressesEcole::invitations($direction) }}">Renvoyer ou annuler une invitation</a></p>
    @endif
    <h2>Attributions</h2>
    @forelse ($equipe as $membre)
        <article class="dossier">
            <h3>{{ $membre->user->name }}</h3>
            <p>{{ $membre->libelle() }} · {{ $membre->campus?->displayName($sites) ?? 'Tout l’établissement' }}</p>
            <p><strong>{{ $membre->etatLisible() }}</strong></p>
            <x-dates-mandat :debut="$membre->starts_at" :fin="$membre->ends_at"/>
            <p><a href="{{ AdressesEcole::equipeHistorique($direction, $membre) }}">Historique de cet accès</a></p>
            @if (!$membre->revoked_at && in_array($membre->role, [\App\Enums\RoleEcole::GestionnaireDePage, \App\Enums\RoleEcole::ResponsableDePage], true))
                <form method="post" action="{{ AdressesEcole::equipeQuestions($direction, $membre) }}">
                    @csrf
                    <input type="hidden" name="autoriser" value="{{ $membre->can_answer_enquiries ? '0' : '1' }}">
                    <p class="indication">
                        Questions reçues : <strong>{{ $membre->can_answer_enquiries ? 'Autorisé à répondre' : 'Non autorisé' }}</strong>
                        · <x-ui.bouton second>{{ $membre->can_answer_enquiries ? 'Retirer ce droit' : 'Autoriser à répondre' }}</x-ui.bouton>
                    </p>
                </form>
            @endif
            @if (!$membre->revoked_at && (!$membre->ends_at || $membre->ends_at->isFuture()))
                <details>
                    <summary>Modifier l’accès</summary>
                    <form method="post" action="{{ AdressesEcole::equipeModifier($direction, $membre) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $membre->revision }}">
                        <label>Motif privé <textarea name="motif" minlength="3" maxlength="500" required></textarea></label>
                        @if ($membre->status->value === 'suspendu')
                            <button name="geste" value="retablir">Rétablir</button>
                        @else
                            <button name="geste" value="suspendre">Suspendre</button>
                        @endif
                        <button name="geste" value="retirer">Retirer définitivement</button>
                    </form>
                </details>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucune attribution dans ce périmètre.</x-ui.vide>
    @endforelse
    {{ $equipe->links() }}
</x-mise-en-page>
