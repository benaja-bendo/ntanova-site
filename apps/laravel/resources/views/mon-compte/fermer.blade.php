@use('App\Actions\Identite\FermerCompte')
<x-mise-en-page titre="Fermer mon compte">
    @if ($travail === 'relais')
        <x-ui.message>Avant la fermeture, NTanova vérifie vos relevés et vos paiements de relais. Vous pourrez suivre votre demande dans Mon compte.</x-ui.message>
        <p><x-ui.bouton href="{{ route('aide.index', ['motif' => 'fermeture']) }}#demander">Demander la fermeture de mon compte</x-ui.bouton></p>
    @elseif ($travail === 'equipe')
        <x-ui.message>Avant de fermer votre compte, confiez vos responsabilités à un autre membre de l’équipe NTanova.</x-ui.message>
    @elseif ($directions->isNotEmpty())
        <h2>Qui prend la suite&nbsp;?</h2>
        <p>Ces établissements ont besoin d’une nouvelle direction avant la fermeture de votre compte.</p>
        @foreach ($directions as $mandat)
            <x-ui.bloc>
                <h3>{{ $mandat->institution->name }} · {{ $mandat->campus?->displayName() ?? 'Toute l’école' }}</h3>
                <p>Le promoteur de l’école ou NTanova nomme la prochaine direction. Quand elle aura accepté, vous pourrez fermer votre compte ici.</p>
                <form method="post" action="{{ route('aide.ouvrir') }}">
                    @csrf
                    <input type="hidden" name="motif" value="depart">
                    <input type="hidden" name="mandat" value="{{ $mandat->id }}">
                    <x-ui.confirmation name="accord" value="on">J’accepte que NTanova lise cette demande et en parle au promoteur de l’école.</x-ui.confirmation>
                    <button>Demander mon remplacement</button>
                </form>
            </x-ui.bloc>
        @endforeach
        <p>Votre compte et votre école restent ouverts.</p>
    @else
        <h2>Ce qui s’arrête tout de suite</h2>
        <ul>
            <li>Vous perdez l’accès à votre compte sur tous vos appareils.</li>
            <li>Vos accès aux écoles prennent fin, et vos questions aux écoles sont closes.</li>
        </ul>
        <h2>Ce qui est effacé après {{ FermerCompte::JOURS }} jours</h2>
        <p>Votre nom, votre adresse e-mail et vos moyens de connexion.</p>
        <h2>Ce qui reste</h2>
        <ul>
            <li>Les décisions prises pour une école, avec leur date, mais sans votre nom.</li>
            <li>Les notes et les documents qu’une école garde dans ses dossiers.</li>
            <li>Vos échanges avec les écoles, jusqu’à 12 mois après leur fin. Ce que vous y avez écrit n’est pas modifié.</li>
            <li>Une copie dans nos sauvegardes, jusqu’à trente jours de plus.</li>
        </ul>
        <h2>Si vous changez d’avis</h2>
        <p>Pendant {{ FermerCompte::JOURS }} jours, connectez-vous et choisissez « Rouvrir mon compte ». Il faudra ensuite demander un nouvel accès à chaque école.</p>
        <details class="dossier" @if ($errors->any()) open @endif>
            <summary>Je veux fermer mon compte</summary>
            <form method="post" action="{{ route('mon-compte.fermer.confirmer') }}">
                @csrf
                @if ($personne->password)
                    <label for="mot_de_passe">Mot de passe actuel</label>
                    <input id="mot_de_passe" type="password" name="mot_de_passe" required autocomplete="current-password">
                    <x-erreur champ="mot_de_passe" viser/>
                @endif
                <x-ui.confirmation>J’ai compris quelles données seront effacées et lesquelles seront conservées.</x-ui.confirmation>
                <x-erreur champ="confirmation" viser/>
                <button value="retirer">Fermer mon compte</button>
            </form>
        </details>
    @endif
    <p><a class="lien-compte" href="{{ route('mon-compte.profil') }}">Retour au profil</a></p>
    <p class="indication"><a class="lien-compte" href="{{ route('confidentialite') }}#compte-et-ecoles">Lire la page Confidentialité</a></p>
</x-mise-en-page>
