@use('App\Actions\Invitations\InviterDansUneEcole')
@use('App\Actions\Invitations\InviterPlusieurs')
@use('App\Models\SchoolInvitation')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
<x-mise-en-page :mandat="$mandat" titre="Inviter plusieurs personnes">
    <x-contexte :mandat="$mandat"/>
    @if ($lignes)
        @php($pretes = $lignes->where('etat', InviterPlusieurs::PRETE)->count())
        <h2>Vérifiez chaque ligne</h2>
        <ul class="liste-simple">
            @foreach ($lignes as $ligne)
                @php($prete = $ligne['etat'] === InviterPlusieurs::PRETE)
                <li><strong>{{ $ligne['adresse'] }}</strong> <x-ui.etat :ton="$prete && $restantes ? 'publie' : 'incomplet'">{{ $prete && ! $restantes ? 'À envoyer plus tard' : $ligne['etat'] }}</x-ui.etat></li>
            @endforeach
        </ul>
        @if ($pretes && ! $restantes)
            <x-ui.message>La limite de {{ InviterDansUneEcole::LIMITE_PAR_HEURE }} invitations par heure est atteinte. Réessayez à partir de {{ $reprise }}, heure de Brazzaville.</x-ui.message>
        @elseif ($pretes > $restantes)
            <x-ui.message>Vous pouvez encore en envoyer {{ $restantes }} pendant cette heure. Les autres pourront partir à partir de {{ $reprise }}, heure de Brazzaville.</x-ui.message>
        @endif
        @if ($pretes && $restantes)
            <form method="POST" action="{{ AdressesEcole::invitationsPlusieurs($mandat, 'envoyer') }}">
                @csrf
                <input type="hidden" name="campus_id" value="{{ $lieu }}">
                <input type="hidden" name="liste" value="{{ $liste }}">
                <p>Chaque personne pourra seulement lire la page et ses demandes en cours, sans rien changer.@if ($pretes < $lignes->count()) Les lignes qui ne sont pas prêtes ne partiront pas.@endif</p>
                <button name="geste" value="envoyer">Envoyer {{ Enseignement::nombre(min($pretes, $restantes), 'invitation', 'invitations') }}</button>
            </form>
        @endif
        <h2>Corriger la liste</h2>
    @else
        <p>Collez les adresses de votre personnel. Chaque personne reçoit une invitation à son nom et a {{ SchoolInvitation::VALIDITE_EN_JOURS }} jours pour l’accepter, avec cette adresse.</p>
        <p>Au début, chacune pourra seulement lire la page et ses demandes en cours, sans rien changer. Pour confier davantage à quelqu’un, <a href="{{ AdressesEcole::invitations($mandat) }}">invitez cette personne seule</a> et choisissez ce que vous lui confiez.</p>
    @endif
    <form method="POST" action="{{ AdressesEcole::invitationsPlusieurs($mandat, 'verifier') }}">
        @csrf
        @if ($sites->count() === 1)
            <input type="hidden" name="campus_id" value="{{ $sites->first()->id }}">
        @else
            <label for="campus_id">Pour quel lieu&nbsp;? (obligatoire)</label>
            <select id="campus_id" name="campus_id" required>
                <option value="">Choisir un lieu</option>
                @foreach ($sites as $site)
                    <option value="{{ $site->id }}" @selected(old('campus_id', $lieu) === $site->id)>{{ $site->nomEtVille($sites) }}</option>
                @endforeach
            </select>
            <x-erreur champ="campus_id" viser/>
        @endif
        <label for="liste">Adresses e-mail, une par ligne (obligatoire)</label>
        <textarea id="liste" name="liste" rows="8" maxlength="10000" required autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="aide-liste">{{ old('liste', $liste) }}</textarea>
        <x-erreur champ="liste" viser/>
        <p class="indication" id="aide-liste">{{ InviterDansUneEcole::LIMITE_PAR_HEURE }} adresses au plus par heure. Seulement des adultes qui travaillent dans l’école : jamais des élèves. Rien ne part avant votre vérification.</p>
        <button @class(['secondaire' => $lignes])>Vérifier la liste</button>
    </form>
    <p><a class="lien-compte" href="{{ AdressesEcole::invitations($mandat) }}">Voir les invitations envoyées</a></p>
</x-mise-en-page>
