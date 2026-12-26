@php($famille=$role==='famille')
@php($prefixe=$famille?'famille':'scolarite')
@use('App\Support\Demandes\Motif')
<x-mise-en-page :titre="$famille ? 'Suivre un enfant' : 'Rejoindre une école'">
    <x-essai-scolaire/>
    @if ($famille)
        <p>Utilisez votre propre compte. Présentez une demande par enfant et par année. Vous ne pouvez pas inviter quelqu’un d’autre à la place de l’école.</p>
    @endif
    <p>Cette démarche concerne une inscription existante. Elle ne vaut pas admission. L’établissement vérifie chaque demande avant de donner un accès.</p>
    <details @if($selection || ($errors->any() && ! $errors->has('message'))) open @endif>
        <summary>Demander le rattachement</summary>
        <form method="post" action="{{ route($prefixe.'.demander') }}">
            @csrf
            <label>Établissement et site
                <select name="site" required>
                    <option value="">Choisir</option>
                    @foreach ($sites as $site)
                        <option value="{{ $site->id }}" @selected(old('site',$selection)===$site->id)>{{ $site->institution->name }} · {{ $site->nomEtVille() }} · nº {{ $site->public_number }}</option>
                    @endforeach
                </select>
            </label>
            <label>Référence fournie par l’école
                <input name="reference" maxlength="40" value="{{ old('reference') }}" required>
            </label>
            <label>Année scolaire
                <input name="annee" placeholder="2026-2027" maxlength="9" value="{{ old('annee') }}" required>
            </label>
            <x-ui.confirmation name="fictif">Cette demande concerne un dossier fictif.</x-ui.confirmation>
            <button>Envoyer la demande</button>
        </form>
    </details>
    <h2>Mes demandes et invitations</h2>
    @forelse ($liens as $item)
        <article class="dossier">
            <h3>{{ $item->campus->institution->name }}</h3>
            <p>{{ $item->campus->displayName() }} · {{ $item->school_year }} · {{ $item->reference }}</p>
            <p>{{ $item->inscription?->terminee() ? 'Inscription terminée' : ($item->invitationEchue() ? 'Invitation échue' : \App\Models\AcademicLink::ETATS[$item->status]) }}</p>
            @if ($item->status==='invitation')
                <p>Invitation de l’école · {{ $item->mandat?->libelle() ?? 'Mandat à vérifier' }}. Réponse avant le {{ $item->invitation_expires_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}. Fin de l’inscription le {{ $item->inscription->ends_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.</p>
            @endif
            @foreach ($item->dialogue as $message)
                <p><strong>{{ $message['auteur'] }}</strong> · {{ $message['texte'] }}</p>
            @endforeach
            @if ($famille && $item->autorisationFamiliale && in_array($item->status,['invitation','actif','suspendu'],true))
                @include('famille.perimetre',['autorisation'=>$item->autorisationFamiliale])
            @endif
            @if ($famille && $item->status==='actif' && $item->autorisationFamiliale?->aReexaminer())
                <p>L’accès a pris fin. L’école doit vérifier de nouveau votre lien.</p>
            @elseif ($item->status==='actif' && $item->inscription && ! $item->inscription->terminee())
                <p>À la date de début, choisissez l’établissement puis la fonction dans <a href="{{ route('mon-compte') }}">Mon compte</a>.</p>
            @endif
            @if (in_array($item->status,\App\Models\AcademicLink::OUVERTS,true))
                <form method="post" action="{{ route($prefixe.'.repondre',$item) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    <input type="hidden" name="demande" value="{{ $item->id }}">
                    @if ($item->status==='precision')
                        <x-ui.champ nom="message" :id="'message-'.$item->id" :libelle="Motif::REPONSE" aide="Sans pièce d’identité." lignes="3" maxlength="300" :fautif="old('demande') === $item->id">{{ old('demande') === $item->id ? old('message') : '' }}</x-ui.champ>
                        <button name="geste" value="repondre">Répondre à l’école</button>
                    @elseif ($item->status==='invitation' && !$item->invitationEchue() && ! $item->inscription->terminee() && !$item->mandat)
                        <p>Cette invitation doit être réexaminée par l’école.</p>
                    @elseif ($item->status==='invitation' && !$item->invitationEchue() && ! $item->inscription->terminee())
                        <button name="geste" value="accepter">Accepter le rattachement</button>
                    @endif
                    <button class="secondaire" name="geste" value="retirer">{{ match($item->status){'actif','suspendu'=>'Rendre cet accès','invitation'=>'Refuser l’invitation', default=>'Retirer ma demande'} }}</button>
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Vous n’avez aucune demande en cours.</x-ui.vide>
    @endforelse
    {{ $liens->links() }}
</x-mise-en-page>
