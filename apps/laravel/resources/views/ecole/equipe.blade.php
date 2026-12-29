@use('App\Enums\RoleEcole')
@use('App\Support\AccesEnPhrases')
@use('App\Support\AdressesEcole')
@php
    $fini = fn ($membre) => $membre->revoked_at || ($membre->ends_at && ! $membre->ends_at->isFuture());
    [$anciens, $presents] = $equipe->getCollection()->partition($fini);
    $moi = auth()->user();
@endphp
<x-mise-en-page :mandat="$direction" titre="Mon équipe">
    <div class="tete-liste">
        <x-contexte :mandat="$direction"/>
        <x-ui.bouton href="{{ AdressesEcole::invitations($direction) }}">Inviter une personne</x-ui.bouton>
    </div>

    <div class="pp-equipe-grille">
        <section aria-labelledby="titre-qui">
            <h2 id="titre-qui" class="mt-0">Qui fait quoi</h2>
            <article class="dossier membre pp-equipe-moi">
                <div class="pp-equipe-tete">
                    <div>
                        <h3>{{ $moi->name }} <span class="pp-pill pp-pill-direct">Vous · {{ $direction->libelle() }}</span></h3>
                        <p class="indication m-0">{{ $moi->email }}</p>
                    </div>
                </div>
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
                            <label for="motif-{{ $membre->id }}">Motif <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                            <textarea id="motif-{{ $membre->id }}" name="motif" rows="2" minlength="3" maxlength="500" required placeholder="Noté dans l’historique de cet accès">{{ old('membre') === $membre->id ? old('motif') : '' }}</textarea>
                            @if (old('membre') === $membre->id)<x-erreur champ="motif" viser/>@endif
                            @if ($membre->status->value === 'suspendu')
                                <p><button class="secondaire" name="geste" value="retablir">Rouvrir l’accès</button></p>
                            @else
                                <p><button class="secondaire" name="geste" value="suspendre">Mettre en pause</button></p>
                            @endif
                            <p><button name="geste" value="retirer">Retirer l’accès</button></p>
                            <p class="indication">La pause ou le retrait prend effet immédiatement. Après un retrait, une nouvelle invitation sera nécessaire.</p>
                        </form>
                        <p><a class="lien-compte" href="{{ AdressesEcole::equipeHistorique($direction, $membre) }}">Historique de cet accès</a></p>
                    </details>
                </article>
            @endforeach
            @if ($presents->isEmpty() && $equipe->onFirstPage())
                <x-ui.vide>Personne d’autre n’a accès à votre école pour le moment.</x-ui.vide>
            @endif
        </section>

        <div class="pp-equipe-cote">
            @if ($invitations->count())
                <section aria-labelledby="titre-attente">
                    <h2 id="titre-attente" class="mt-0">Invitations sans réponse</h2>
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
                <h2 id="titre-rare" @class(['mt-0' => $invitations->isEmpty()])>Plus rarement</h2>
                @if ($anciens->isNotEmpty())
                    <details class="dossier">
                        <summary>Anciens accès</summary>
                        <div class="lignes-courtes mt-2">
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
                    <x-ui.ligne href="{{ AdressesEcole::fonctions($direction) }}"><strong>Composer un accès sur mesure</strong><span>Définir des droits spécifiques par collaborateur</span></x-ui.ligne>
                    <x-ui.ligne href="{{ route('acces.consequences', [$direction->institution_id, 'mandat' => $direction->id]) }}"><strong>Passer la main</strong><span>Transférer la direction de l’établissement</span></x-ui.ligne>
                </div>
            </section>
        </div>
    </div>
    {{ $equipe->links() }}
</x-mise-en-page>
