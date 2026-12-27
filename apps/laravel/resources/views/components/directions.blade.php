@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Support\Demandes\Place')
@props(['ecole', 'portees', 'titre' => null])
{{-- Qui dirige l'école et chacun de ses sites. Lu par NTanova (on tutoie) et par le promoteur (on vouvoie). --}}
@foreach ($portees as $p)
    @php
        $sites = collect($portees)->pluck('site');
        $cle = $p['site']?->id ?? 'ecole';
        $repris = old('formulaire');
        $nomme = $repris === 'nommer-'.$cle;
        $conteste = $repris === 'ouvrir-'.$cle;
        $jour = fn ($date) => $date->copy()->timezone('Africa/Brazzaville')->format('d/m/Y à H:i');
        $sortant = $p['sortant'];
        $expiree = $p['expiree'];
        $garde = $repris === 'garder-'.$cle;
    @endphp
    <article class="dossier" id="direction-{{ $cle }}">
        <h3>{{ $p['site']?->nomEtVille($sites) ?? 'Toute l’école' }}</h3>
        @if ($sortant)
            <p><strong>{{ $sortant->user->name }}</strong> dirige{{ $sortant->status->value === 'suspendu' ? ', mais son accès est suspendu' : '' }}.@unless ($titre) <a href="{{ route('admin.utilisateurs.voir', $sortant->user_id) }}">Voir ses accès</a>@endunless</p>
            @if ($sortant->ends_at)<p>Son rôle s’arrête le {{ $jour($sortant->ends_at) }}.</p>@endif
        @elseif ($p['vacance'])
            <x-ui.message>Direction vacante. Personne d’autre ne prend cette place automatiquement.</x-ui.message>
        @elseif (! $p['site'])
            <p>Personne ne dirige toute l’école. C’est facultatif : chaque lieu peut avoir sa propre direction.{{ count($portees) > 2 ? ' Ce poste sert à changer ce qui est commun, comme le nom ou le logo.' : '' }}</p>
        @else
            <p>Personne n’a encore été nommé ici.</p>
        @endif
        @if ($p['suivant'])
            <p><strong>{{ $p['suivant']->user->name }}</strong> dirigera à partir du {{ $jour($p['suivant']->starts_at) }}.</p>
        @elseif ($p['sienne'])
            <p>Vous avez invité <strong>{{ $p['sienne']->email }}</strong> à diriger. Cette personne peut accepter jusqu’au {{ $jour($p['sienne']->expires_at) }}, heure de Brazzaville.</p>
            <p class="indication">Une erreur dans l’adresse&nbsp;? <a href="{{ route('contact', ['sujet' => 'ecole']) }}">Demandez à NTanova d’annuler cette invitation</a>, en donnant le nom de l’école et cette adresse. Vous pourrez ensuite inviter quelqu’un d’autre.</p>
        @elseif ($p['attente'] && $titre)
            <p>NTanova a déjà invité une personne à diriger. Elle peut accepter jusqu’au {{ $jour($p['attente']->expires_at) }}, heure de Brazzaville.</p>
            <p class="indication">Ce n’est pas votre choix&nbsp;? <a href="{{ route('contact', ['sujet' => 'ecole']) }}">Écrivez à NTanova</a>, en donnant le nom de l’école.</p>
        @elseif ($p['attente'])
            <p>Une invitation à diriger attend une réponse. <a href="{{ route('admin.invitations.index') }}">Voir les invitations</a></p>
        @elseif ($expiree)
            <x-ui.message>L’invitation a expiré le {{ $jour($expiree->expires_at) }} : personne ne l’a acceptée. {{ $titre ? 'Vous pouvez inviter' : 'Tu peux inviter' }} de nouveau, à la même date ou à une autre.</x-ui.message>
        @endif
        @switch ($p['mode'])
            @case('gele') <x-ui.message>Un désaccord est ouvert : personne ne peut être nommé ici.</x-ui.message> @break
            @case('confirmation') <p class="indication">Un promoteur doit d’abord confirmer sa fonction.</p> @break
            @case('collectif') <p class="indication">Plusieurs promoteurs : NTanova vérifie qu’ils sont d’accord avant de nommer.</p> @break
            @case('public') <p class="indication">École publique : NTanova vérifie la décision de l’autorité compétente avant de nommer.</p> @break
            @case('promoteur')
                @if (! $titre)
                    <p class="indication">C’est au promoteur de choisir la direction, depuis son compte.</p>
                @elseif (! $p['attente'])
                    <p class="indication">C’est à vous de choisir la direction.</p>
                @endif
                @break
            @default <p class="indication">Pas de promoteur vérifié : NTanova examine la nomination.</p>
        @endswitch
        @if ($p['site'] && $p['site']->private_status !== 'ouvert')
            <x-ui.message>L’espace privé {{ $p['site']->private_status === 'suspendu' ? 'est suspendu' : 'n’est pas encore ouvert' }} : personne n’y entre pour le moment, et personne ne peut y être nommé. <a href="#titre-prive">Voir l’espace privé</a></x-ui.message>
        @endif
        @if ($p['peutNommer'])
            <details class="detail-fiche" @if ($nomme) open @endif>
                <summary>{{ $sortant ? 'Remplacer '.$sortant->user->name : 'Nommer la direction' }}</summary>
                <form method="post" action="{{ $titre ? route('promoteur.nommer', $titre) : Place::garder(route('admin.gouvernance.nommer', $ecole)) }}" @if ($nomme) id="saisie" data-non-envoye @endif>
                    @csrf
                    <input type="hidden" name="formulaire" value="nommer-{{ $cle }}">
                    <input type="hidden" name="site" value="{{ $p['site']?->id }}">
                    <input type="hidden" name="sortant" value="{{ $sortant?->id }}">
                    @if ($nomme && $errors->has('nomination'))<p class="erreur" role="alert">{{ $errors->first('nomination') }}</p>@endif
                    <x-ui.champ nom="email" :id="'email-'.$cle" libelle="Adresse e-mail de la personne qui dirigera" type="email" maxlength="254" autocomplete="off" required :fautif="$nomme" :value="$nomme ? old('email') : ''"/>
                    <x-ui.champ nom="effet" :id="'effet-'.$cle" libelle="À partir de quand (facultatif, heure de Brazzaville)" type="datetime-local" :fautif="$nomme" :value="$nomme ? old('effet') : $expiree?->takes_office_at->copy()->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i')"
                        :aide="$sortant ? 'Sans date, le changement se fait quand la personne accepte. Avec une date, '.$sortant->user->name.' perd la direction ce jour-là, même si la personne n’a pas encore répondu.' : 'Sans date, la personne dirige dès qu’elle accepte.'"/>
                    <x-verification-direction :id="$cle" :promoteur="(bool) $titre" :mode="$p['mode']" :repris="$nomme"/>
                    <x-ui.bouton>Relire avant d’inviter</x-ui.bouton>
                </form>
            </details>
        @endif
        @if (! $titre && $sortant && $expiree?->directionSurLeDepart()?->is($sortant))
            <details class="detail-fiche" @if ($garde) open @endif>
                <summary>Garder {{ $sortant->user->name }} à la direction</summary>
                <form method="post" action="{{ Place::garder(route('admin.invitations.annuler', $expiree)) }}" @if ($garde) id="saisie" data-non-envoye @endif>
                    @csrf
                    <input type="hidden" name="formulaire" value="garder-{{ $cle }}">
                    <input type="hidden" name="retour" value="direction">
                    @if ($garde)<x-erreur champ="invitation"/>@endif
                    <p>Son départ prévu le {{ $jour($sortant->ends_at) }} sera annulé.</p>
                    <x-ui.champ nom="motif" :id="'garder-'.$cle" libelle="Motif de l’annulation" aide="Reste dans l’administration." :lignes="2" minlength="3" maxlength="500" required :fautif="$garde">{{ $garde ? old('motif') : '' }}</x-ui.champ>
                    <x-ui.bouton second>Relire avant de garder</x-ui.bouton>
                </form>
            </details>
        @endif
        @if ($p['mode'] !== 'gele')
            <details class="detail-fiche" @if ($conteste) open @endif>
                <summary>Signaler un désaccord</summary>
                <form method="post" action="{{ $titre ? route('promoteur.ouvrir', $titre) : Place::garder(route('admin.gouvernance.ouvrir', $ecole)) }}" @if ($conteste) id="saisie" data-non-envoye @endif>
                    @csrf
                    <input type="hidden" name="formulaire" value="ouvrir-{{ $cle }}">
                    <input type="hidden" name="site" value="{{ $p['site']?->id }}">
                    <p>Plus personne ne pourra être nommé ici, et les nominations à venir seront annulées.{{ $sortant ? ' '.$sortant->user->name.' garde ses fonctions.' : '' }}</p>
                    <p>{{ DesaccordOuvert::A_L_OUVERTURE }}</p>
                    <x-ui.champ nom="motif" :id="'desaccord-'.$cle" libelle="Qui n’est pas d’accord, et sur quoi" :lignes="3" minlength="3" maxlength="500" required :fautif="$conteste">{{ $conteste ? old('motif') : '' }}</x-ui.champ>
                    <x-ui.bouton second>{{ $titre ? 'Signaler ce désaccord à NTanova' : 'Relire avant d’ouvrir le désaccord' }}</x-ui.bouton>
                </form>
            </details>
        @endif
    </article>
@endforeach
