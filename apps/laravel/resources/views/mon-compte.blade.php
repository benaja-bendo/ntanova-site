@use('App\Support\Enseignement')
@use('App\Support\ServicesScolaires')
@php
    $personne = auth()->user();
    $enAttente = $personne->two_factor_secret && ! $personne->two_factor_confirmed_at;
    $actif = $personne->two_factor_secret && $personne->two_factor_confirmed_at;
    $montrerCodes = $enAttente || in_array(session('status'), ['two-factor-authentication-confirmed', 'recovery-codes-generated'], true);
    $rienEnCours = $reponses->isEmpty() && ! $attentes && ! $question && $invitations->isEmpty() && $ecoles->isEmpty() && $titresEnAttente->isEmpty()
        && ! $accesEnCours && $fermees->isEmpty() && ! $administration && ! $relais && empty($demarches);
@endphp
<x-mise-en-page titre="Mon compte">
    @if ($reponses->isNotEmpty())
        <section class="reponses-ecoles" id="reponses">
            <h2>{{ $reponses->count() === 1 ? 'L’école vous a répondu' : 'Des écoles vous ont répondu' }}</h2>
            @foreach ($reponses->take(3) as $reponse)
                <x-ui.ligne href="{{ route('dialogue.lire', $reponse) }}">
                    <strong>{{ Str::before($reponse->destination, ' · ') }}</strong>
                    <span>« {{ $reponse->debutDeLaReponse() }} »</span>
                    @if ($reponse->estNonLuPourVisiteur())<span><x-ui.etat ton="urgent">Non lu</x-ui.etat></span>@endif
                </x-ui.ligne>
            @endforeach
        </section>
    @endif
    @if ($question)
        <x-ui.ligne href="{{ $question['url'] }}"><strong>Reprendre votre question pour {{ $question['ecole'] }}</strong>@if ($question['libelle'])<span>{{ $question['libelle'] }}</span>@endif</x-ui.ligne>
    @endif

    @if ($ecoles->isNotEmpty() || $titresEnAttente->isNotEmpty() || $enseigne || $accesEnCours || $fermees->isNotEmpty() || $administration || $relais)
    <section id="espaces">
    @if ($administration || $relais)
        <h2>Mes espaces NTanova</h2>
        @if ($administration)<x-ui.ligne href="{{ route('admin') }}">Administration</x-ui.ligne>@endif
        @if ($relais)<x-ui.ligne href="{{ route('relais') }}">Espace relais</x-ui.ligne>@endif
    @endif
    @if ($ecoles->isNotEmpty() || $titresEnAttente->isNotEmpty() || $enseigne || $accesEnCours || $fermees->isNotEmpty())
    <h2>Mes écoles</h2>
    @foreach ($titresEnAttente as $titre)
        <form class="dossier" method="post" action="{{ route('promoteur.accepter',$titre) }}">
            @csrf
            <p>NTanova a vérifié votre qualité de promoteur pour {{ $titre->institution->name }} · {{ $titre->campus?->displayName() ?? 'Tout l’établissement' }}.</p>
            <button>Confirmer ma fonction de promoteur</button>
        </form>
    @endforeach
    @if ($enseigne)
        <x-ui.ligne href="{{ route('enseignement.index') }}"><strong>Mes cours</strong><span>Faire l’appel et suivre vos groupes</span></x-ui.ligne>
    @endif
    @foreach ($ecoles as $ecole)
        <x-ui.ligne href="{{ route('ecole.choisir', $ecole) }}"><strong>{{ $ecole->name }}</strong><span>Accéder à mon école</span></x-ui.ligne>
        @foreach($ecole->campuses as $site)
            <a class="lien-compte" href="{{ $site->adressePublique() }}/">Voir la page publique · {{ $site->label ?: $site->city }} (nº {{ $site->public_number }})</a>
        @endforeach
    @endforeach
    <x-ecoles-fermees :sites="$fermees"/>
    @if ($fonctionSuspendue)
        <p>Un ou plusieurs de vos accès sont en pause. Consultez le détail dans « Mes accès et mes départs ».</p>
    @endif
    @if ($accesEnCours)
        <p><a class="lien-compte" href="{{ route('acces.index') }}">Mes accès et mes départs</a></p>
    @endif
    @endif
    </section>
    @endif

    @if ($invitations->isNotEmpty())
        <h2 id="invitations">Invitations reçues</h2>
    @endif
    <x-erreur champ="invitation" />
    @foreach ($invitations as $invitation)
        <article class="dossier">
            <h3>{{ $invitation->institution->name }}@if ($invitation->campus) · {{ $invitation->campus->displayName() }}@endif</h3>
            <p>Ce que l’école vous confie&nbsp;: {{ \App\Support\AccesEnPhrases::confie($invitation) }}</p>
            @if ($invitation->fonction && ! $invitation->fonction->estLeModele())<p class="indication">Accès « {{ $invitation->fonction->name }} »</p>@endif
            <x-dates-mandat :debut="$invitation->access_starts_at ?? $invitation->takes_office_at" :fin="$invitation->access_ends_at"/>
            <p class="indication">Vous pouvez répondre jusqu’au {{ $invitation->expires_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.</p>
            <form method="POST" action="{{ route('mon-compte.invitations.accepter', $invitation) }}">
                @csrf
                <button type="submit">Accepter</button>
            </form>
            <form method="POST" action="{{ route('mon-compte.invitations.refuser', $invitation) }}">
                @csrf
                <x-ui.bouton second>Refuser</x-ui.bouton>
            </form>
        </article>
    @endforeach

    @if ($rienEnCours)
        <section>
            <h2>Trouver une école</h2>
            <p>Cherchez une école ou une formation, lisez sa page, puis posez-lui votre question. Sa réponse arrivera ici.</p>
            <p><x-ui.bouton href="{{ route('annuaire') }}/">Chercher une école</x-ui.bouton></p>
        </section>
    @endif

    <h2 id="demandes">Mes demandes</h2>
    <div class="demarches">
        <p><a class="lien-compte" href="{{ route('dialogue.index') }}">Mes messages aux écoles @if ($reponses->isNotEmpty()) · {{ Enseignement::nombre($reponses->count(), 'réponse', 'réponses') }}@endif @if ($attentes) · {{ Enseignement::nombre($attentes, 'question sans réponse', 'questions sans réponse').' pour le moment' }}@endif</a></p>
    @if (ServicesScolaires::actif('famille'))
        <p><a class="lien-compte" href="{{ route('famille.demandes') }}">Suivre un enfant</a></p>
    @endif
    @if (ServicesScolaires::actif())
        <p><a class="lien-compte" href="{{ route('scolarite.demandes') }}">Rejoindre une école et suivre mes demandes</a></p>
    @endif
    @unless ($rienEnCours)
        <p><a class="lien-compte" href="{{ route('annuaire') }}/">Chercher une école ou une formation</a></p>
    @endunless
    </div>
    @if (! empty($demarches))
        <h3>Suivi de mes démarches actives et passées</h3>
        <ul>
            @foreach ($demarches as $demarche)
                <li>
                    <a class="lien-compte" href="{{ $demarche['lien'] }}">{{ $demarche['type'] }} · {{ $demarche['objet'] }}</a><br>
                    <strong>{{ $demarche['etat'] }}</strong> · {{ $demarche['date'] }}<br>
                    {{ $demarche['suite'] }}
                </li>
            @endforeach
        </ul>
    @endif
    <details>
        <summary>Autres demandes</summary>
        <div class="demarches">
        @if (ServicesScolaires::actif('archives'))
            <p><a class="lien-compte" href="{{ route('archives.suivi') }}">Corrections de mes archives</a></p>
        @endif
        <p><a class="lien-compte" href="{{ route('signalements.index') }}">Signaler une école absente</a></p>
        <p><a class="lien-compte" href="{{ route('representation.index') }}">Représenter une école</a></p>
        @unless ($relais)
            <p><a class="lien-compte" href="{{ route('candidature.index') }}">Devenir relais ou suivre ma candidature</a></p>
        @endunless
        </div>
        {{-- « Voir mes invitations », ailleurs sur le site, arrive ici quand il n'y en a pas : il faut le dire. --}}
        @if ($invitations->isEmpty())<p id="invitations">Aucune invitation en attente.</p>@endif
    </details>

    <h2 id="securite">Mes réglages</h2>
    <p><strong>{{ $personne->name }}</strong><br>{{ $personne->email }}</p>
    @include('mon-compte.reglages')

    <h3>Sécurité</h3>
    <x-ui.bloc>
        <h4>Autres appareils connectés</h4>
        <p>En cas de perte d’appareil ou de connexion sur un ordinateur partagé, fermez toutes vos autres sessions sans quitter cet appareil.</p>
        <form method="POST" action="{{ route('mon-compte.sessions.fermer') }}">
            @csrf
            @if ($personne->password)
                <label for="mot_de_passe_sessions">Mot de passe actuel</label>
                <input id="mot_de_passe_sessions" type="password" name="mot_de_passe_sessions" required autocomplete="current-password">
                <x-erreur champ="mot_de_passe_sessions" />
            @endif
            <button type="submit" class="secondaire">Fermer mes autres sessions</button>
        </form>
    </x-ui.bloc>
    @if (config('espaces.hotes'))
        <p>La déconnexion ferme le site, l’école et l’espace relais dans ce navigateur. Les autres appareils restent connectés.</p>
    @endif

    @if (! $personne->password)
        <p>Pour configurer la double vérification, il faut d’abord un mot de passe : déconnectez-vous, puis choisissez « Mot de passe oublié ? » sur la page de connexion.</p>
    @endif
    @if ($enAttente)
        <p>Scannez ce code avec une application d’authentification, puis saisissez le code qu’elle affiche.</p>
        <div>{!! $personne->twoFactorQrCodeSvg() !!}</div>
        <p>Pas de caméra ? Saisissez cette clé dans l’application : <code>{{ decrypt($personne->two_factor_secret) }}</code></p>
        <form method="POST" action="{{ route('two-factor.confirm') }}">
            @csrf
            <label for="code">Code à 6 chiffres</label>
            <input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required>
            <x-erreur champ="code" sac="confirmTwoFactorAuthentication" />
            <button type="submit">Activer la double vérification</button>
        </form>
    @elseif ($actif)
        @if (session('status') !== 'two-factor-authentication-confirmed')<p>La double vérification est active.</p>@endif
        <h4>Appareil de secours</h4>
        <p>Pour changer d’appareil, reconnectez-vous avec celui que vous gardez puis confirmez votre mot de passe dans les dix minutes.</p>
        @if ($personne->backup_two_factor_secret)
            <form method="POST" action="{{ route('appareil.perte') }}">@csrf
                <button>Conserver cet appareil et retirer l’autre</button>
            </form>
        @elseif (session('appareil.id') === $personne->id && session('appareil.expiration') > now()->timestamp)
            <p>Saisissez cette clé sur le deuxième appareil dans les cinq minutes.</p>
            <code>{{ decrypt(session('appareil.cle')) }}</code>
            <form method="POST" action="{{ route('appareil.confirmer') }}">@csrf
                <label for="confirmation">Code à six chiffres du deuxième appareil</label>
                <input type="text" name="code" id="confirmation" inputmode="numeric" autocomplete="one-time-code" required>
                <x-erreur champ="code"/>
                <button>Confirmer cet appareil</button>
            </form>
        @else
            <form method="POST" action="{{ route('appareil.preparer') }}">@csrf
                <button>Ajouter un appareil de secours</button>
            </form>
        @endif
    @else
        <p>La double vérification n’est pas active.</p>
        <form method="POST" action="{{ route('two-factor.enable') }}">
            @csrf
            <button type="submit">Activer la double vérification</button>
        </form>
    @endif

    @if ($montrerCodes)
        <p>Codes de secours : gardez-les en lieu sûr, chacun ne sert qu’une fois.</p>
        <ul>
            @foreach ($personne->recoveryCodes() as $codeDeSecours)
                <li><code>{{ $codeDeSecours }}</code></li>
            @endforeach
        </ul>
    @endif

    @if ($actif)
        <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}">
            @csrf
            <button type="submit">Générer de nouveaux codes de secours</button>
        </form>
    @endif

    @if ($personne->two_factor_secret)
        <form method="POST" action="{{ route('two-factor.disable') }}">
            @csrf
            @method('DELETE')
            <button type="submit">{{ $actif ? 'Désactiver la double vérification' : 'Annuler l’activation' }}</button>
        </form>
    @endif

    <nav aria-label="Aide et fermeture">
        <a href="{{ route('aide.index') }}">Demander de l’aide</a>
        <a href="{{ route('mon-compte.fermer') }}">Fermer mon compte</a>
    </nav>
</x-mise-en-page>
