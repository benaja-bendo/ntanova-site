@php
    $personne = auth()->user();
    $enAttente = $personne->two_factor_secret && ! $personne->two_factor_confirmed_at;
    $actif = $personne->two_factor_secret && $personne->two_factor_confirmed_at;
    $montrerCodes = $enAttente || in_array(session('status'), ['two-factor-authentication-confirmed', 'recovery-codes-generated'], true);
@endphp
<x-mise-en-page titre="Mon compte">
    <div class="identite-compte">
        <p><strong>{{ $personne->name }}</strong><br>{{ $personne->email }}</p>
        <a class="lien-compte" href="{{ route('annuaire') }}/">Voir l’annuaire</a>
    </div>
    @if ($question)
        <a class="choix" href="{{ $question['url'] }}"><strong>Reprendre votre question pour {{ $question['ecole'] }}</strong>@if ($question['libelle'])<span>{{ $question['libelle'] }}</span>@endif</a>
    @endif
    <nav class="sections-compte" aria-label="Dans mon compte">
        <a href="#espaces">Mes espaces</a>
        <a href="#invitations">Invitations @if($invitations->count())({{ $invitations->count() }})@endif</a>
        <a href="#demandes">Demandes</a>
        <a href="#securite">Sécurité</a>
    </nav>

    <section id="espaces">
    <h2>Mes établissements</h2>
    @foreach ($titresEnAttente as $titre)
        <form class="dossier" method="post" action="{{ route('promoteur.accepter',$titre) }}">
            @csrf
            <p>NTanova a vérifié votre qualité de promoteur de {{ $titre->institution->name }} · {{ $titre->campus?->displayName() ?? 'Tout l’établissement' }}.</p>
            <button>Confirmer ma fonction de promoteur</button>
        </form>
    @endforeach
    @forelse ($ecoles as $ecole)
        <a class="choix" href="{{ route('ecole.choisir', $ecole) }}"><strong>{{ $ecole->name }}</strong><span>Accéder à mon école</span></a>
        @foreach($ecole->campuses as $site)
            <a class="lien-compte" href="{{ $site->adressePublique() }}/">Voir la page publique · {{ $site->label ?: $site->city }} (nº {{ $site->public_number }})</a>
        @endforeach
    @empty
        <p>Aucun accès actif. Vous pouvez accepter une invitation adressée à votre compte.</p>
    @endforelse
    @if ($fonctionSuspendue)
        <p>Une ou plusieurs de vos fonctions sont suspendues. Consultez le détail dans « Mes accès et mes départs ».</p>
    @endif
    <p><a class="lien-compte" href="{{ route('acces.index') }}">Mes accès et mes départs</a></p>
    @if ($administration || $relais)
        <h2>Mes espaces NTanova</h2>
        @if ($administration)<a class="choix" href="{{ route('admin') }}">Administration</a>@endif
        @if ($relais)<a class="choix" href="{{ route('relais') }}">Espace relais</a>@endif
    @endif
    </section>
    <h2 id="invitations">Invitations reçues</h2>
    <x-erreur champ="invitation" />
    @forelse ($invitations as $invitation)
        @if ($loop->first)<ul>@endif
        <li>
            {{ $invitation->institution->name }}@if ($invitation->campus) · {{ $invitation->campus->displayName() }}@endif<br>
            Rôle : {{ $invitation->libelle() }}<br>
            Vous pouvez répondre jusqu’au {{ $invitation->expires_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.
            <x-dates-mandat :debut="$invitation->access_starts_at ?? $invitation->takes_office_at" :fin="$invitation->access_ends_at"/>
            @if ($invitation->fonction)
                @foreach ($invitation->fonction->permissions as $permission)
                    <p>{{ \App\Models\SchoolFunction::DROITS[$permission] }}</p>
                @endforeach
            @endif
            <form method="POST" action="{{ route('mon-compte.invitations.accepter', $invitation) }}">
                @csrf
                <button type="submit">Accepter</button>
            </form>
            <form method="POST" action="{{ route('mon-compte.invitations.refuser', $invitation) }}">
                @csrf
                <button type="submit">Refuser</button>
            </form>
        </li>
        @if ($loop->last)</ul>@endif
    @empty
        <p>Aucune invitation en attente.</p>
    @endforelse

    <h2 id="demandes">Mes demandes</h2>
    <div class="demarches">
        <p><a class="lien-compte" href="{{ route('dialogue.index') }}">Mes messages aux écoles @if ($reponses) · {{ $reponses }} {{ $reponses === 1 ? 'réponse' : 'réponses' }}@endif @if ($nonLus) ({{ $nonLus }} non {{ $nonLus === 1 ? 'lu' : 'lus' }})@endif</a></p>
    @if (\App\Support\ServicesScolaires::actif())
        <p><a class="lien-compte" href="{{ route('scolarite.demandes') }}">Rejoindre une école et suivre mes demandes</a></p>
    @endif
    @if (\App\Support\ServicesScolaires::actif('professeur'))
        <p><a class="lien-compte" href="{{ route('enseignement.index') }}">Mes affectations de professeur</a></p>
    @endif
    @if (\App\Support\ServicesScolaires::actif('archives'))
        <p><a class="lien-compte" href="{{ route('archives.suivi') }}">Corrections de mes archives</a></p>
    @endif
    @if (\App\Support\ServicesScolaires::actif('famille'))
        <p><a class="lien-compte" href="{{ route('famille.demandes') }}">Suivre un enfant et mes demandes de représentant</a></p>
    @endif
    <p><a class="lien-compte" href="{{ route('signalements.index') }}">Signaler une école absente</a></p>
    <p><a class="lien-compte" href="{{ route('representation.index') }}">Représenter une école</a></p>
    @unless ($relais)
        <p><a class="lien-compte" href="{{ route('candidature.index') }}">Devenir relais ou suivre ma candidature</a></p>
    @endunless
    </div>
    <p><a class="lien-compte" href="{{ route('aide.index') }}">Besoin d’aide ou de fermer mon compte</a></p>

    @if (! empty($demarches))
        <h3>Suivi de mes démarches actives et passées</h3>
        <ul>
            @foreach ($demarches as $demarche)
                <li>
                    <strong>{{ $demarche['type'] }}</strong> · {{ $demarche['objet'] }} —
                    <em>{{ $demarche['etat'] }}</em> ({{ $demarche['date'] }}).
                    {{ $demarche['suite'] }}
                    <a href="{{ $demarche['lien'] }}">Ouvrir</a>
                </li>
            @endforeach
        </ul>
    @endif

    <h2 id="securite">Sécurité</h2>
    @include('mon-compte.reglages')

    <h2>Double vérification et sessions</h2>
    <section class="dossier">
        <h3>Autres appareils connectés</h3>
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
    </section>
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
        <h3>Appareil de secours</h3>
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

</x-mise-en-page>
