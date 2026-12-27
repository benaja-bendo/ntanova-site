@use('App\Enums\RoleEcole')
@use('App\Support\AccesEnPhrases')
@use('App\Support\AdressesEcole')
@php
    $fini = fn ($membre) => $membre->revoked_at || ($membre->ends_at && ! $membre->ends_at->isFuture());
    [$anciens, $presents] = $equipe->getCollection()->partition($fini);
@endphp
<x-mise-en-page :mandat="$direction" titre="Mon équipe">
    <x-contexte :mandat="$direction"/>
    <p><x-ui.bouton href="{{ AdressesEcole::invitations($direction) }}">Inviter une personne</x-ui.bouton></p>

    <section aria-labelledby="titre-qui">
        <h2 id="titre-qui">Qui fait quoi</h2>
        <article class="dossier membre">
            <h3>Vous</h3>
            <p>Vous dirigez l’école&nbsp;: vous tenez la page, répondez aux parents et choisissez qui vous aide.</p>
        </article>
        @foreach ($presents as $membre)
            <article class="dossier membre" id="membre-{{ $membre->id }}">
                <h3>{{ $membre->user->name }}</h3>
                @if ($membre->status->value === 'suspendu')<p><x-ui.etat ton="incomplet">Accès en pause</x-ui.etat></p>
                @elseif ($membre->starts_at?->isFuture())<p><x-ui.etat>Pas encore commencé</x-ui.etat></p>@endif
                <p>{{ AccesEnPhrases::membre($membre) }}</p>
                @if ($membre->fonction && ! $membre->fonction->estLeModele())<p class="indication">Accès « {{ $membre->fonction->name }} »</p>@endif
                @if ($sites->count() > 1 || ! $membre->campus_id)<p class="indication">{{ $membre->campus?->displayName($sites) ?? 'Tous les lieux de l’école' }}</p>@endif
                <x-dates-mandat :debut="$membre->starts_at" :fin="$membre->ends_at"/>
                <details @if ($errors->has('motif') && old('membre') === $membre->id) open @endif>
                    <summary>Changer ou retirer cet accès</summary>
                    @if (in_array($membre->role, [RoleEcole::GestionnaireDePage, RoleEcole::ResponsableDePage], true))
                        <form method="post" action="{{ AdressesEcole::equipeQuestions($direction, $membre) }}">
                            @csrf
                            <input type="hidden" name="autoriser" value="{{ $membre->can_answer_enquiries ? '0' : '1' }}">
                            <x-ui.bouton second>{{ $membre->can_answer_enquiries ? 'Ne plus lui confier les questions des parents' : 'Lui confier aussi les questions des parents' }}</x-ui.bouton>
                        </form>
                    @endif
                    <form method="post" action="{{ AdressesEcole::equipeModifier($direction, $membre) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $membre->revision }}">
                        <input type="hidden" name="membre" value="{{ $membre->id }}">
                        <label for="motif-{{ $membre->id }}">Pourquoi&nbsp;? (obligatoire, gardé dans l’historique de cet accès)</label>
                        <textarea id="motif-{{ $membre->id }}" name="motif" rows="2" minlength="3" maxlength="500" required>{{ old('membre') === $membre->id ? old('motif') : '' }}</textarea>
                        @if (old('membre') === $membre->id)<x-erreur champ="motif" viser/>@endif
                        @if ($membre->status->value === 'suspendu')
                            <p><button class="secondaire" name="geste" value="retablir">Rouvrir l’accès</button></p>
                        @else
                            <p><button class="secondaire" name="geste" value="suspendre">Mettre en pause</button></p>
                        @endif
                        <p><button name="geste" value="retirer">Retirer l’accès</button></p>
                        <p class="indication">La pause ou le retrait vaut tout de suite, même si la personne est connectée. Après un retrait, il faudra une nouvelle invitation.</p>
                    </form>
                    <p><a class="lien-compte" href="{{ AdressesEcole::equipeHistorique($direction, $membre) }}">Historique de cet accès</a></p>
                </details>
            </article>
        @endforeach
        @if ($presents->isEmpty() && $equipe->onFirstPage())
            <x-ui.vide>Personne d’autre n’a accès à votre école ici.</x-ui.vide>
        @endif
    </section>

    @if ($invitations->count())
        <section aria-labelledby="titre-attente">
            <h2 id="titre-attente">Invitations sans réponse</h2>
            <div class="lignes-courtes">
                @foreach ($invitations as $invitation)
                    <x-ui.ligne href="{{ AdressesEcole::invitations($direction) }}#invitation-{{ $invitation->id }}">
                        <strong>{{ $invitation->destinataire() }}</strong>
                        <span>@if ($invitation->fonction && ! $invitation->fonction->estLeModele()){{ $invitation->fonction->name }} · @endif{{ AccesEnPhrases::invitation($invitation) }}</span>
                    </x-ui.ligne>
                @endforeach
            </div>
        </section>
    @endif

    <section aria-labelledby="titre-rare">
        <h2 id="titre-rare">Plus rarement</h2>
        @if ($anciens->isNotEmpty())
            <details>
                <summary>Anciens accès</summary>
                <div class="lignes-courtes">
                    @foreach ($anciens as $membre)
                        <x-ui.ligne href="{{ AdressesEcole::equipeHistorique($direction, $membre) }}">
                            <strong>{{ $membre->user->name }}</strong>
                            <span>{{ $membre->revoked_at ? 'Accès retiré le '.$membre->revoked_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') : 'Accès terminé le '.$membre->ends_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}</span>
                        </x-ui.ligne>
                    @endforeach
                </div>
            </details>
        @endif
        <div class="lignes-courtes">
            <x-ui.ligne href="{{ AdressesEcole::fonctions($direction) }}"><strong>Composer un accès sur mesure</strong><span>Quand les choix de l’invitation ne conviennent pas</span></x-ui.ligne>
            <x-ui.ligne href="{{ route('acces.consequences', [$direction->institution_id, 'mandat' => $direction->id]) }}"><strong>Passer la main</strong><span>Vous quittez la direction ; NTanova ou le promoteur prépare la suite</span></x-ui.ligne>
        </div>
    </section>
    {{ $equipe->links() }}
</x-mise-en-page>
