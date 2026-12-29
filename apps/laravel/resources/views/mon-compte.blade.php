@use('App\Support\Enseignement')
@use('App\Support\ServicesScolaires')
@php
    $salutation = $personne->salutation();
    $aDesEchanges = $nombreReponses || $attentes || $demarches->isNotEmpty();
    $aCompleter = $demarches->where('attend', true);
    $aSuivre = $reponses->isNotEmpty() || $question || $aCompleter->isNotEmpty() || $invitations->isNotEmpty() || $titresEnAttente->isNotEmpty();
    $aDesEspaces = $ecoles->isNotEmpty() || $titresEnAttente->isNotEmpty() || $enseigne || $accesEnCours || $fermees->isNotEmpty() || $administration || $relais;
    $rienEnCours = ! $aSuivre && ! $aDesEspaces && ! $aDesEchanges;
@endphp
<x-mise-en-page titre="Mon compte">
    <x-slot:entete>
        <header class="co-tete" id="securite">
            <div>
                <h1>{{ $salutation }}</h1>
                @if ($salutation === 'Bonjour')<p>{{ $personne->nom }}</p>@endif
                <p>{{ $personne->courriel }}</p>
                <a class="co-profil" href="{{ route('mon-compte.profil') }}"><x-public.icone nom="compte"/>Profil et sécurité<x-public.icone nom="chevron"/></a>
            </div>
            <img src="/build/assets/compte-fleuve.webp" width="550" height="275" alt="">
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
            <h2>Une question pour une école&nbsp;?</h2>
            <p>Écrivez-lui depuis sa page. Vous retrouverez sa réponse dans vos messages.</p>
            <a class="bouton" href="{{ route('annuaire') }}/">Chercher une école <x-public.icone nom="fleche"/></a>
        </section>
    @endif
    <x-erreur champ="invitation" viser/>
    @if ($invitations->isNotEmpty())
        <section id="invitations">
            <h2>Mes invitations</h2>
            @include('mon-compte.invitations')
        </section>
    @else
        {{-- Lien direct « Voir mes invitations » lorsque la liste est vide. --}}
        <p id="invitations" class="co-sans-invitation" tabindex="-1">Aucune invitation en attente.</p>
    @endif

    <div @class(['co-deux', 'co-avec-espaces' => $aDesEspaces])>
        @if ($aDesEspaces)
            <section id="espaces">
                <h2>Mes espaces</h2>
                @foreach ($titresEnAttente as $titre)
                    <form class="dossier" method="post" action="{{ route('promoteur.accepter',$titre) }}">
                        @csrf
                        <p>NTanova a vérifié votre qualité de promoteur pour {{ $titre->institution->name }} · {{ $titre->campus?->displayName() ?? 'Tout l’établissement' }}.</p>
                        <button>Confirmer ma fonction de promoteur</button>
                    </form>
                @endforeach
                @foreach ($ecoles->take($apercu) as $ecole)
                    <x-ui.ligne class="choix-ecole" href="{{ route('ecole.choisir', $ecole) }}">
                        <x-rond-ecole :ecole="$ecole"/>
                        <div>
                            <strong>{{ $ecole->name }}</strong>
                            <span>{{ $fonctions->get($ecole->id)->pluck('nom')->unique()->implode(' · ') }}</span>
                        </div>
                    </x-ui.ligne>
                @endforeach
                @if ($enseigne)
                    <x-ui.ligne class="co-outil" href="{{ route('enseignement.index') }}"><span class="co-picto"><x-public.icone nom="livre"/></span><div><strong>Mes cours</strong><span>Mes groupes et l’appel</span></div></x-ui.ligne>
                @endif
                <x-ecoles-fermees :sites="$fermees"/>
                @if ($fonctionSuspendue)
                    <p>Un ou plusieurs de vos accès sont en pause.</p>
                @endif
                @if ($administration)<x-ui.ligne class="co-outil" href="{{ route('admin') }}"><span class="co-picto"><x-public.icone nom="liste"/></span><div><strong>Administration</strong></div></x-ui.ligne>@endif
                @if ($relais)<x-ui.ligne class="co-outil" href="{{ route('relais') }}"><span class="co-picto"><x-public.icone nom="carte"/></span><div><strong>Espace relais</strong></div></x-ui.ligne>@endif
                @if ($ecoles->count() > $apercu)
                    <a class="lien-compte" href="{{ route('mon-compte.espaces') }}">Voir mes {{ $ecoles->count() }} écoles</a>
                @endif
                @if ($accesEnCours)
                    <a class="lien-compte" href="{{ route('acces.index') }}">Mes accès et mes départs</a>
                @endif
            </section>
        @endif
        <section id="demandes">
            <h2>{{ $aDesEchanges ? 'Mon activité' : 'Raccourcis' }}</h2>
            <x-orientation.ligne :href="route('dialogue.index')" icone="message" titre="Mes messages"
                :detail="collect([$nombreReponses ? Enseignement::nombre($nombreReponses, 'réponse', 'réponses') : null, $attentes ? Enseignement::nombre($attentes, 'question en attente', 'questions en attente') : null])->filter()->implode(' · ') ?: null"/>
            <x-orientation.ligne :href="route('mon-compte.demandes')" icone="liste"
                :titre="$demarches->isEmpty() ? 'Faire une demande' : ($demarches->count() > $apercu ? 'Voir toutes mes demandes' : 'Mes demandes')"/>
            @if ($demarches->isNotEmpty())
                <ul class="co-demarches">
                    @foreach ($demarches->take($apercu) as $demarche)<x-demarche :$demarche/>@endforeach
                </ul>
            @endif
            @if ($ecoles->isEmpty() && ServicesScolaires::actif())
                <x-orientation.ligne :href="route('scolarite.demandes')" icone="ecole" titre="Rejoindre une école"/>
                @if (ServicesScolaires::actif('famille'))
                    <x-orientation.ligne :href="route('famille.demandes')" icone="equipe" titre="Suivre un enfant"/>
                @endif
            @endif
            @unless ($rienEnCours)
                <x-orientation.ligne :href="route('annuaire').'/'" icone="recherche" titre="Chercher une école"/>
            @endunless
            @if (! $relais && $rienEnCours)
                <x-orientation.ligne :href="route('candidature.index')" icone="carte" titre="Devenir relais"/>
            @endif
        </section>
    </div>
</x-mise-en-page>
