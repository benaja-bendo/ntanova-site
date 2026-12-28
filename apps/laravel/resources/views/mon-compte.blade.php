@use('App\Support\Enseignement')
@use('App\Support\ServicesScolaires')
@php
    $aCompleter = $demarches->where('attend', true);
    $aSuivre = $reponses->isNotEmpty() || $question || $aCompleter->isNotEmpty() || $invitations->isNotEmpty() || $titresEnAttente->isNotEmpty();
    $aDesEspaces = $ecoles->isNotEmpty() || $titresEnAttente->isNotEmpty() || $invitations->isNotEmpty() || $enseigne || $accesEnCours || $fermees->isNotEmpty() || $administration || $relais;
    $rienEnCours = ! $aSuivre && ! $aDesEspaces && ! $attentes && $demarches->isEmpty();
@endphp
<x-mise-en-page titre="Mon compte">
    <x-slot:entete>
        <header class="co-tete">
            <div>
                <h1>{{ $personne->salutation() }}</h1>
                <p>Votre compte personnel NTanova</p>
            </div>
            <img src="/dessins/ville-brazzaville.svg" width="340" height="220" alt="">
        </header>
    </x-slot:entete>

    @if ($aSuivre)
        <section class="co-suivre" id="reponses" aria-labelledby="titre-suivre">
            <h2 id="titre-suivre">À suivre</h2>
            @foreach ($reponses as $reponse)
                <x-orientation.ligne :href="route('dialogue.lire', $reponse)" icone="message" :class="$reponse->estNonLuPourVisiteur() ? 'co-nouveau' : ''"
                    :titre="($reponse->estNonLuPourVisiteur() ? 'Nouvelle réponse' : 'Réponse').' · '.Str::before($reponse->destination, ' · ')" :detail="'« '.$reponse->debutDeLaReponse().' »'"/>
            @endforeach
            @if ($nombreReponses > $reponses->count())
                <p><a class="lien-compte" href="{{ route('dialogue.index') }}">Voir les {{ $nombreReponses }} réponses</a></p>
            @endif
            @if ($question)
                <x-orientation.ligne :href="$question['url']" icone="crayon" :titre="'Reprendre votre question pour '.$question['ecole']" :detail="$question['libelle']"/>
            @endif
            @if ($invitations->isNotEmpty())
                <x-orientation.ligne href="#invitations" icone="ecole" :titre="$invitations->count() === 1 ? 'Une invitation à examiner' : $invitations->count().' invitations à examiner'"
                    :detail="$invitations->take($apercu)->map(fn ($i) => $i->institution->name)->unique()->implode(', ')"/>
            @endif
            @if ($titresEnAttente->isNotEmpty())
                <x-orientation.ligne href="#espaces" icone="ecole" titre="Une fonction de promoteur à confirmer" :detail="$titresEnAttente->take($apercu)->map(fn ($t) => $t->institution->name)->unique()->implode(', ')"/>
            @endif
            @foreach ($aCompleter->take($apercu) as $demarche)
                <x-orientation.ligne :href="$demarche['lien']" icone="liste" :titre="$demarche['type'].' à compléter'" :detail="$demarche['objet']"/>
            @endforeach
        </section>
    @endif
    @if ($rienEnCours)
        <section class="co-chercher">
            <h2>Où souhaitez-vous apprendre&nbsp;?</h2>
            <p>Lisez la page d’une école, puis posez-lui votre question. Sa réponse arrivera ici.</p>
            <p><a class="bouton" href="{{ route('annuaire') }}/">Chercher une école <x-public.icone nom="fleche"/></a></p>
        </section>
    @endif

    <div class="co-deux">
        <section id="securite">
            <h2>Mes informations</h2>
            <p class="co-qui"><strong>{{ $personne->nom }}</strong><span>{{ $personne->courriel }}</span></p>
            <p><a class="lien-compte" href="{{ route('mon-compte.profil') }}">Profil et sécurité</a></p>
        </section>

        @if ($aDesEspaces)
            <section id="espaces">
                <h2>{{ $ecoles->isNotEmpty() || $invitations->isNotEmpty() || $titresEnAttente->isNotEmpty() || $enseigne || $accesEnCours || $fermees->isNotEmpty() ? 'Mes écoles' : 'Mes espaces NTanova' }}</h2>
                @foreach ($titresEnAttente as $titre)
                    <form class="dossier" method="post" action="{{ route('promoteur.accepter',$titre) }}">
                        @csrf
                        <p>NTanova a vérifié votre qualité de promoteur pour {{ $titre->institution->name }} · {{ $titre->campus?->displayName() ?? 'Tout l’établissement' }}.</p>
                        <button>Confirmer ma fonction de promoteur</button>
                    </form>
                @endforeach
                @if ($invitations->isNotEmpty())<div id="invitations">@include('mon-compte.invitations')</div>@endif
                @if ($enseigne)
                    <x-ui.ligne href="{{ route('enseignement.index') }}"><strong>Mes cours</strong><span>Faire l’appel et suivre vos groupes</span></x-ui.ligne>
                @endif
                @foreach ($ecoles->take($apercu) as $ecole)
                    <x-ui.ligne href="{{ route('ecole.choisir', $ecole) }}"><strong>{{ $ecole->name }}</strong><span>Accéder à mon école</span></x-ui.ligne>
                @endforeach
                <x-ecoles-fermees :sites="$fermees"/>
                @if ($fonctionSuspendue)
                    <p>Un ou plusieurs de vos accès sont en pause. Consultez le détail dans « Mes accès et mes départs ».</p>
                @endif
                @if ($administration)<x-ui.ligne href="{{ route('admin') }}"><strong>Administration</strong></x-ui.ligne>@endif
                @if ($relais)<x-ui.ligne href="{{ route('relais') }}"><strong>Espace relais</strong></x-ui.ligne>@endif
                @if ($ecoles->isNotEmpty())
                    <p><a class="lien-compte" href="{{ route('mon-compte.espaces') }}">{{ $ecoles->count() > $apercu ? 'Voir mes '.$ecoles->count().' écoles' : 'Mes fonctions et les pages publiques' }}</a></p>
                @endif
                @if ($accesEnCours)
                    <p><a class="lien-compte" href="{{ route('acces.index') }}">Mes accès et mes départs</a></p>
                @endif
            </section>
        @endif
    </div>
    <x-erreur champ="invitation" />

    <section id="demandes">
        <h2>Mes démarches</h2>
        <x-orientation.ligne :href="route('dialogue.index')" icone="message" titre="Mes messages aux écoles"
            :detail="collect([$nombreReponses ? Enseignement::nombre($nombreReponses, 'réponse', 'réponses') : null, $attentes ? Enseignement::nombre($attentes, 'question sans réponse', 'questions sans réponse').' pour le moment' : null])->filter()->implode(' · ') ?: null"/>
        @if ($demarches->isNotEmpty())
            <ul class="co-demarches">
                @foreach ($demarches->take($apercu) as $demarche)<x-demarche :$demarche/>@endforeach
            </ul>
        @endif
        <x-orientation.ligne :href="route('mon-compte.demandes')" icone="liste" :titre="$demarches->count() > $apercu ? 'Voir toutes mes demandes' : 'Suivre ou commencer une demande'"
            :detail="collect([ServicesScolaires::actif() ? 'Rejoindre une école' : null, ServicesScolaires::actif('famille') ? 'Suivre un enfant' : null, 'Représenter une école', 'Signaler une école absente', $relais ? null : 'Devenir relais'])->filter()->implode(' · ')"/>
        @unless ($rienEnCours)
            <x-orientation.ligne :href="route('annuaire').'/'" icone="recherche" titre="Chercher une école ou une formation"/>
        @endunless
        {{-- « Voir mes invitations », ailleurs sur le site, arrive ici quand il n'y en a pas : il faut le dire. --}}
        @if ($invitations->isEmpty())<p id="invitations" class="indication">Aucune invitation en attente.</p>@endif
    </section>
</x-mise-en-page>
