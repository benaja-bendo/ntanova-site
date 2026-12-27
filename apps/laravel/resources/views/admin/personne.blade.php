@use('App\Actions\Identite\FermerCompte')
@use('App\Enums\Role')
@use('App\Models\AccessCase')
@use('App\Support\AccesEnPhrases')
@use('App\Support\Enseignement')
@php
    $moi = $personne->id === auth()->id();
    $repris = old('formulaire');
    $lieu = fn ($un) => $un->campus ? ($un->institution?->name ?? 'École').' · '.$un->campus->nomEtVille() : ($un->institution?->nomEtLieux() ?? 'École').' · toute l’école';
    $jour = fn ($date) => Enseignement::date($date->copy()->timezone('Africa/Brazzaville'));
    $aDonner = array_values(array_filter(Role::delegables(), fn ($role) => ! in_array($role, $fonctions, true)));
    $rien = $mandats->isEmpty() && $titres->isEmpty() && $fonctions === [] && ! $relais;
@endphp
<x-mise-en-page :titre="$personne->name" :retour="['adresse' => route('admin.utilisateurs.index', array_filter(['liste' => $liste])), 'libelle' => 'Personnes']">
    <p class="indication">{{ $personne->email }} · {{ $personne->email_verified_at ? 'Adresse confirmée' : 'Adresse pas encore confirmée' }} · Compte créé le {{ $jour($personne->created_at) }}</p>
    @if ($personne->erased_at)
        <x-ui.message>Compte fermé par la personne le {{ $jour($personne->closed_at) }}. Son nom et son adresse sont effacés.</x-ui.message>
    @elseif ($personne->closed_at)
        <x-ui.message>Compte fermé par la personne le {{ $jour($personne->closed_at) }}. Elle peut le rouvrir jusqu’à l’effacement de son nom, le {{ $jour(FermerCompte::effacementLe($personne)) }}.</x-ui.message>
    @endif
    @if ($moi)<x-ui.message>C’est ton propre compte. Un autre membre de l’équipe doit changer tes accès.</x-ui.message>@endif
    @if ($rien)<x-ui.vide>Aucun accès pour le moment : cette personne a seulement un compte.</x-ui.vide>@endif

    @if ($mandats->isNotEmpty())
        <section aria-labelledby="titre-ecoles">
            <h2 id="titre-ecoles">Dans les écoles</h2>
            @foreach ($mandats as $un)
                <article class="dossier">
                    <h3>{{ $un->libelle() }} · {{ $lieu($un) }}</h3>
                    <p>{{ AccesEnPhrases::membre($un) }}</p>
                    <p class="indication">{{ $un->etatLisible() }} · depuis le {{ $jour($un->starts_at ?? $un->granted_at) }}@if ($un->ends_at) · jusqu’au {{ $jour($un->ends_at) }}@endif</p>
                    @if ($un->seuleDirection())<x-ui.message>Personne d’autre ne dirige ce lieu.</x-ui.message>@endif
                    @if ($un->institution && ! $un->institution->trashed())<p><a class="lien-compte" href="{{ route('admin.gouvernance.voir', $un->institution_id) }}">Voir qui dirige cette école</a></p>@endif
                </article>
            @endforeach
            <p class="indication">La direction de chaque école suspend ou retire les accès de son équipe.</p>
        </section>
    @endif

    @if ($titres->isNotEmpty())
        <section aria-labelledby="titre-promoteur">
            <h2 id="titre-promoteur">Promoteur</h2>
            @foreach ($titres as $un)
                <article class="dossier">
                    <h3>{{ $lieu($un) }}</h3>
                    <p>{{ $un->accepted_at ? 'Choisit qui dirige cette école.' : 'Doit encore confirmer cette fonction dans « Mon compte ».' }}</p>
                    @if ($un->institution && ! $un->institution->trashed())<p><a class="lien-compte" href="{{ route('admin.gouvernance.voir', $un->institution_id) }}">Voir les promoteurs de cette école</a></p>@endif
                </article>
            @endforeach
        </section>
    @endif

    @if ($invitations->isNotEmpty() || $representations->isNotEmpty() || $aides->isNotEmpty())
        <section aria-labelledby="titre-attente">
            <h2 id="titre-attente">En attente</h2>
            <ul class="lignes-relais">
                @foreach ($invitations as $un)
                    <li><a href="{{ route('admin.invitations.index') }}#liste-invitations"><span><strong>Invitation · {{ $un->libelle() }}</strong><span class="indication">{{ $lieu($un) }} · jusqu’au {{ $jour($un->expires_at) }}</span></span></a></li>
                @endforeach
                @foreach ($representations as $un)
                    <li><a href="{{ route('admin.representation.index') }}#demande-{{ $un->id }}"><span><strong>Demande à représenter une école · {{ $un->role->libelle() }}</strong><span class="indication">{{ $un->campus->institution?->name ?? 'École indisponible' }} · {{ $un->campus->nomEtVille() }}</span></span></a></li>
                @endforeach
                @foreach ($aides as $un)
                    <li><a href="{{ route('aide.acces.consulter', $un) }}"><span><strong>Demande d’aide</strong><span class="indication">{{ AccessCase::MOTIFS[$un->topic] }}</span></span></a></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($fonctions !== [] || ! $moi)
        <section aria-labelledby="titre-equipe" id="equipe">
            <h2 id="titre-equipe">Équipe NTanova</h2>
            @forelse ($fonctions as $role)
                <article class="dossier">
                    <h3>{{ $role->libelle() }}</h3>
                    <p>Peut {{ $role->permet() }}.</p>
                    @if (! in_array($role, Role::delegables(), true))
                        <p class="indication">Cette fonction ne se donne pas et ne se retire pas depuis l’administration.</p>
                    @elseif (! $moi)
                        <form method="post" action="{{ route('admin.roles.modifier') }}">
                            @csrf
                            <input type="hidden" name="email" value="{{ $personne->email }}">
                            <input type="hidden" name="role" value="{{ $role->value }}">
                            <x-ui.bouton name="geste" value="retirer">Retirer cette fonction</x-ui.bouton>
                        </form>
                    @endif
                </article>
            @empty
                <p class="indication">Aucune fonction dans l’équipe.</p>
            @endforelse
            @if (! $moi && $aDonner !== [] && $personne->email_verified_at)
                <details class="detail-fiche" @if ($repris === 'fonction') open @endif>
                    <summary>Donner une fonction</summary>
                    <form method="post" action="{{ route('admin.roles.modifier') }}" @if ($repris === 'fonction') id="saisie" data-non-envoye @endif>
                        @csrf
                        <input type="hidden" name="formulaire" value="fonction">
                        <input type="hidden" name="email" value="{{ $personne->email }}">
                        @include('admin.roles-choix', ['roles' => $aDonner])
                        <x-ui.bouton name="geste" value="attribuer" second>Relire avant de donner</x-ui.bouton>
                    </form>
                </details>
            @endif
        </section>
    @endif

    @if ($relais || in_array($candidature?->status, ['acceptee', 'suspendue', 'attente'], true))
        <section aria-labelledby="titre-relais" id="collecte">
            <h2 id="titre-relais">Relais</h2>
            @if ($candidature?->status === 'attente' && ! $relais)
                <p>Sa candidature attend une réponse. <a href="{{ route('admin.relais') }}#candidatures">Voir les candidatures</a></p>
            @else
                <p>{{ $relais ? 'Peut relever des écoles sur le terrain.' : 'Collecte suspendue : ne peut plus relever d’école.' }} <a href="{{ route('admin.relais.voir', $personne) }}">Voir sa page de relais</a></p>
                @unless ($moi)@include('admin.relais-acces', ['actif' => $relais, 'relais' => $personne])@endunless
            @endif
        </section>
    @endif

    <section aria-labelledby="titre-messages" id="messagerie">
        <h2 id="titre-messages">Messages aux écoles</h2>
        <p>{{ $personne->dialogue_blocked_at ? 'Suspendus depuis le '.$jour($personne->dialogue_blocked_at).' : ne peut plus écrire à aucune école.' : 'Peut écrire aux écoles, comme tout compte confirmé.' }}@if ($abus) {{ Enseignement::nombre($abus, 'message signalé', 'messages signalés') }} par une école.@endif</p>
        @if ($personne->dialogue_blocked_at && $personne->dialogue_blocked_reason)<p class="indication">Motif : {{ $personne->dialogue_blocked_reason }}</p>@endif
        @if ($moi)
        @elseif ($personne->dialogue_blocked_at)
            <form method="post" action="{{ route('admin.utilisateurs.dialogue', $personne) }}">
                @csrf
                <x-ui.bouton name="geste" value="retablir" second>Rétablir l’envoi de messages</x-ui.bouton>
            </form>
        @else
            <details class="detail-fiche" @if ($repris === 'messagerie') open @endif>
                <summary>Suspendre l’envoi de messages</summary>
                <form method="post" action="{{ route('admin.utilisateurs.dialogue', $personne) }}" @if ($repris === 'messagerie') id="saisie" data-non-envoye @endif>
                    @csrf
                    <input type="hidden" name="formulaire" value="messagerie">
                    <input type="hidden" name="geste" value="bloquer">
                    <x-ui.champ nom="motif" id="motif-messagerie" libelle="Motif de la suspension" aide="Il reste dans l’administration : la personne ne le lit pas." minlength="3" maxlength="240" required :fautif="$repris === 'messagerie'" :value="$repris === 'messagerie' ? old('motif') : ''"/>
                    <x-ui.bouton second>Relire avant de suspendre</x-ui.bouton>
                </form>
            </details>
        @endif
    </section>

    @if ($finis->isNotEmpty())
        <details class="detail-fiche">
            <summary>Accès terminés ({{ $finis->count() }})</summary>
            <ul>
                @foreach ($finis as $un)<li>{{ $un->libelle() }} · {{ $lieu($un) }} · {{ $un->etatLisible() }} le {{ $jour($un->revoked_at ?? $un->ends_at) }}</li>@endforeach
            </ul>
        </details>
    @endif
    <p class="indication">Les liens d’un élève, d’un parent ou d’un professeur avec une classe restent dans l’école : ils ne se voient pas ici.</p>
</x-mise-en-page>
