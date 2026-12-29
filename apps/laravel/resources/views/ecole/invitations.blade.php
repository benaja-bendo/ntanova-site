@use('App\Actions\Mandats\InviterSelonModele')
@use('App\Enums\RoleEcole')
@use('App\Enums\StatutInvitation')
@use('App\Models\SchoolInvitation')
@use('App\Support\AccesEnPhrases')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
<x-mise-en-page :mandat="$mandat" titre="Inviter une personne">
    <x-contexte :mandat="$mandat"/>
    @if (session('refusees'))
        <x-ui.message>Ces lignes ne sont pas parties&nbsp;:@foreach (session('refusees') as $ligne)<br><strong>{{ $ligne['adresse'] }}</strong> · {{ $ligne['etat'] }}@endforeach</x-ui.message>
    @endif
    <nav class="actions" aria-label="Invitations">
        @if ($invitations->isNotEmpty())<a class="lien-compte" href="#envoyees">Voir les invitations envoyées</a>@endif
        <a class="lien-compte" href="{{ AdressesEcole::invitationsPlusieurs($mandat) }}">Inviter plusieurs personnes d’un coup</a>
    </nav>
    <x-erreur champ="invitation" viser/>
    <x-erreur champ="fonction" viser/>
    <form method="POST" action="{{ AdressesEcole::invitationsStore($mandat) }}">
        @csrf
        <fieldset class="modeles-acces">
            <legend>Que lui confiez-vous&nbsp;? (obligatoire)</legend>
            <x-erreur champ="modele" viser/>
            @foreach (InviterSelonModele::MODELES as $cle => $modele)
                <label class="modele-acces">
                    <input type="radio" name="modele" value="{{ $cle }}" required @checked(old('modele') === $cle)>
                    <span><strong>{{ $modele['nom'] }}</strong><span>{{ $modele['peut'] }}</span>@if ($modele['limite'])<span class="limite">{{ $modele['limite'] }}</span>@endif</span>
                </label>
            @endforeach
            <p class="indication">Les prix, le numéro de téléphone et l’équipe restent à la direction.</p>
            @foreach ($composes as $compose)
                <label class="modele-acces">
                    <input type="radio" name="modele" value="{{ $compose->id }}.{{ $compose->revision }}" required @checked(old('modele') === $compose->id.'.'.$compose->revision)>
                    <span><strong>{{ $compose->name }}</strong><span>{{ AccesEnPhrases::phrase(RoleEcole::Personnel, $compose->permissions) }}</span>@if ($sites->count() > 1 && $compose->campus)<span class="limite">Seulement pour {{ $compose->campus->displayName($sites) }}.</span>@endif</span>
                </label>
            @endforeach
        </fieldset>

        @if ($sites->count() === 1)
            <input type="hidden" name="campus_id" value="{{ $sites->first()->id }}">
            @if ($mandat->campus_id === null)<p>Pour ce lieu&nbsp;: <strong>{{ $sites->first()->nomEtVille($sites) }}</strong></p>@endif
        @else
            <label for="campus_id">Pour quel lieu&nbsp;? (obligatoire)</label>
            <select id="campus_id" name="campus_id" required>
                <option value="">Choisir un lieu</option>
                @foreach ($sites as $site)
                    <option value="{{ $site->id }}" @selected(old('campus_id') === $site->id)>{{ $site->nomEtVille($sites) }}</option>
                @endforeach
            </select>
        @endif
        <x-erreur champ="campus_id" viser/>

        <label for="email">Son adresse e-mail (obligatoire)</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="254" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="aide-email">
        <x-erreur champ="email" viser/>
        <p class="indication" id="aide-email">Invitation valable {{ SchoolInvitation::VALIDITE_EN_JOURS }} jours pour cette adresse.</p>

        <details @if ($errors->hasAny(['debut', 'fin']) || old('debut') || old('fin')) open @endif>
            <summary>Seulement pour un temps (facultatif)</summary>
            <p>Sans date, l’accès va de l’acceptation au retrait. Heure de Brazzaville.</p>
            <label for="debut">Du</label>
            <input id="debut" name="debut" type="datetime-local" value="{{ old('debut') }}">
            <x-erreur champ="debut" viser/>
            <label for="fin">Au</label>
            <input id="fin" name="fin" type="datetime-local" value="{{ old('fin') }}">
            <x-erreur champ="fin" viser/>
        </details>

        <button type="submit">Envoyer l’invitation</button>
    </form>

    <h2 id="envoyees" tabindex="-1">Invitations envoyées</h2>
    @php
        // D'abord celles qui attendent quelque chose ; le reste se replie, compté.
        $parEtat = $invitations->groupBy(fn ($invitation) => $invitation->effectiveStatus()->value);
        $groupe = fn (StatutInvitation $etat) => $parEtat->get($etat->value, collect());
        $compte = collect([
            [$groupe(StatutInvitation::EnAttente)->count(), 'sans réponse', 'sans réponse'],
            [$groupe(StatutInvitation::Expiree)->count(), 'expirée', 'expirées'],
            [$groupe(StatutInvitation::Acceptee)->count(), 'acceptée', 'acceptées'],
            [$groupe(StatutInvitation::Annulee)->count(), 'annulée', 'annulées'],
        ])->filter(fn (array $ligne) => $ligne[0] > 0)->map(fn (array $ligne) => Enseignement::nombre(...$ligne))->implode(' · ');
    @endphp
    @if ($invitations->isEmpty())
        <x-ui.vide>Vous n’avez encore invité personne.</x-ui.vide>
    @else
        <p><strong>{{ $compte }}</strong></p>
        @if ($montrees)<p class="indication">Cette page montre les {{ $montrees }} invitations les plus récentes.</p>@endif
        @foreach ($groupe(StatutInvitation::EnAttente)->concat($groupe(StatutInvitation::Expiree)) as $invitation)
            @include('ecole.equipe.invitation')
        @endforeach
        @foreach ([[StatutInvitation::Acceptee, 'Invitations acceptées'], [StatutInvitation::Annulee, 'Invitations annulées']] as [$etatReplie, $titre])
            @if ($groupe($etatReplie)->isNotEmpty())
                <details>
                    <summary>{{ $titre }} ({{ $groupe($etatReplie)->count() }})</summary>
                    @foreach ($groupe($etatReplie) as $invitation)
                        @include('ecole.equipe.invitation')
                    @endforeach
                </details>
            @endif
        @endforeach
    @endif
    <p><a class="lien-compte" href="{{ AdressesEcole::equipe($mandat) }}">Voir mon équipe</a></p>
</x-mise-en-page>
