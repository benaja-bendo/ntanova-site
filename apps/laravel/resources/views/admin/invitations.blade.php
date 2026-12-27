@use('App\Support\Demandes\Place')
@use('App\Enums\StatutInvitation')
@use('App\Support\DatesScolaires')
<x-mise-en-page titre="Invitations d’école" :retour="Place::versATraiter()">
    <h2 id="inviter">Inviter</h2>
    <p>Vérifie d’abord la désignation auprès de l’école. Quand une direction existe, elle seule invite son équipe. En son absence, vérifie le premier gestionnaire par appel indépendant ou sur place. Ne joins aucun justificatif.</p>

    <form method="get" action="{{ route('admin.invitations.index') }}#inviter" aria-label="Rechercher un établissement pour inviter">
        @if ($liste)<input type="hidden" name="liste" value="{{ $liste }}">@endif
        @if ($statutInv !== '')<input type="hidden" name="statut_inv" value="{{ $statutInv }}">@endif
        <label for="inv-q-ecole">Rechercher un établissement ou un site ({{ $etablissements->total() }} au total)</label>
        <input id="inv-q-ecole" type="search" name="recherche_ecole" value="{{ $rechercheEcole }}" placeholder="Nom d’établissement ou ville">
        <button type="submit" class="secondaire">Filtrer les établissements</button>
    </form>

    <form method="POST" action="{{ route('admin.invitations.store') }}" @if (old('email')) id="saisie" data-non-envoye @endif>
        @csrf
        <input type="hidden" name="formulaire" value="inviter">
        @if (old('formulaire') === 'inviter')<x-erreur champ="invitation"/>@endif
        <label for="email">Adresse e-mail de la personne</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="254">
        <x-erreur champ="email" />

        <label for="institution_id">Établissement (page {{ $etablissements->currentPage() }}/{{ $etablissements->lastPage() }})</label>
        <select id="institution_id" name="institution_id" required>
            <option value="">Choisir l’école</option>
            @if ($ecoleSelectionnee && ! $etablissements->getCollection()->contains('id', $ecoleSelectionnee->id))
                <option value="{{ $ecoleSelectionnee->id }}" selected>{{ $ecoleSelectionnee->nomEtLieux() }} (sélection conservée)</option>
            @endif
            @foreach ($etablissements as $etablissement)
                <option value="{{ $etablissement->id }}" @selected(($ecoleSelectionnee?->id ?? old('institution_id')) === $etablissement->id)>{{ $etablissement->nomEtLieux() }}</option>
            @endforeach
        </select>
        {{ $etablissements->fragment('inviter')->links() }}
        <x-erreur champ="institution_id" />

        <label for="campus_id">Site (vide : tout l’établissement, pour un directeur)</label>
        <select id="campus_id" name="campus_id">
            <option value="">—</option>
            @if ($ecoleSelectionnee && ! $etablissements->getCollection()->contains('id', $ecoleSelectionnee->id))
                <optgroup label="{{ $ecoleSelectionnee->name }} (sélection conservée)">
                    @foreach ($ecoleSelectionnee->campuses as $site)
                        <option value="{{ $site->id }}" @selected(old('campus_id') === $site->id)>{{ $site->nomEtVille($ecoleSelectionnee->campuses) }}@if ($site->publication === \App\Enums\Publication::Retiree) · fiche retirée (direction seulement) @elseif ($site->publication === \App\Enums\Publication::Brouillon) · brouillon @endif</option>
                    @endforeach
                </optgroup>
            @endif
            @foreach ($etablissements as $etablissement)
                <optgroup label="{{ $etablissement->nomEtLieux() }}">
                    @foreach ($etablissement->campuses as $site)
                        <option value="{{ $site->id }}" @selected(old('campus_id') === $site->id)>{{ $site->nomEtVille($etablissement->campuses) }}@if ($site->publication === \App\Enums\Publication::Retiree) · fiche retirée (direction seulement) @elseif ($site->publication === \App\Enums\Publication::Brouillon) · brouillon @endif</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
        <x-erreur champ="campus_id" />

        <label for="role">Rôle</label>
        <select id="role" name="role" required>
            <option value="">Choisir le rôle</option>
            @foreach ($roles as $role)
                <option value="{{ $role->value }}" @selected(old('role') === $role->value)>{{ $role->libelle() }}</option>
            @endforeach
        </select>
        <x-erreur champ="role" />

        <label for="verification_channel">Comment as-tu vérifié la désignation ?</label>
        <select id="verification_channel" name="verification_channel" required>
            <option value="">—</option>
            @foreach ($canaux as $canal)
                <option value="{{ $canal->value }}" @selected(old('verification_channel') === $canal->value)>{{ $canal->libelle() }}</option>
            @endforeach
        </select>
        <x-erreur champ="verification_channel" />

        <label for="verified_on">Date de la vérification</label>
        <input id="verified_on" type="date" name="verified_on" max="{{ DatesScolaires::aujourdhui() }}" required value="{{ old('verified_on') }}">
        <x-erreur champ="verified_on" />

        <label for="verification_note">Note (300 caractères au plus, jamais de pièce d’identité)</label>
        <input id="verification_note" type="text" name="verification_note" required value="{{ old('verification_note') }}" maxlength="300">
        <x-erreur champ="verification_note" />

        <p class="indication">Tu reliras la personne, l’école et le rôle avant l’envoi.</p>
        <button type="submit">Relire l’invitation</button>
    </form>

    <h2 id="liste-invitations">Invitations ({{ $invitations->total() }})</h2>
    <form method="post" action="{{ route('admin.invitations.chercher') }}" aria-label="Filtrer les invitations" data-sans-garde>
        @csrf
        @if ($rechercheEcole !== '')<input type="hidden" name="recherche_ecole" value="{{ $rechercheEcole }}">@endif
        <label for="inv-q">Adresse ou établissement</label>
        <input id="inv-q" type="search" name="recherche_inv" value="{{ $rechercheInv }}">
        <label for="inv-statut">État</label>
        <select id="inv-statut" name="statut_inv">
            <option value="">Tous les états</option>
            @foreach (StatutInvitation::cases() as $etat)
                <option value="{{ $etat->value }}" @selected($statutInv === $etat->value)>{{ $etat->libelle() }}</option>
            @endforeach
        </select>
        <button type="submit" class="secondaire" data-patience="Recherche…">Filtrer</button>
    </form>

    @forelse ($invitations as $invitation)
        @if ($loop->first)<ul>@endif
        <x-invitation :invitation="$invitation" :admin="true"
            :annuler="route('admin.invitations.annuler', $invitation)"
            :renvoyer="route('admin.invitations.renvoyer', $invitation)" />
        @if ($loop->last)</ul>@endif
    @empty
        <x-ui.vide>Aucune invitation.</x-ui.vide>
    @endforelse
    {{ $invitations->fragment('liste-invitations')->links() }}
</x-mise-en-page>
